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

namespace tests\unit\Espo\Tools\UserReaction;

use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Value\ValueAccessor;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Notification\AccessChecker as NotificationAccessChecker;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\UserReaction\NotificationService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class NotificationServiceActorRedactionTest extends TestCase
{
    public function testNotifyNoteOmitsActorUserIdAndUserNameWhenActorNotReadable(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $actor = $this->createUserMock('actor-secret', 'Secret Actor');
        $streamService = $this->createMock(StreamService::class);
        $accessChecker = $this->createMock(NotificationAccessChecker::class);

        $recipient = $this->createRecipientUser('rec-1');
        $parent = $this->createGenericEntity('Account', 'acc-1', 'Public Account');

        $savedNotification = null;
        $this->stubRepositories($entityManager, $recipient, $savedNotification);
        $entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);

        $streamService->method('checkIsFollowed')->with($parent, 'rec-1')->willReturn(true);

        $accessChecker->expects($this->once())->method('checkNote')->willReturn(true);
        $accessChecker->method('getLoadedEntity')->with('Account', 'acc-1')->willReturn($parent);
        $accessChecker->method('getScopeForbiddenAttributeList')->willReturn([]);
        $accessChecker->method('checkFieldRead')
            ->with($recipient, Note::ENTITY_TYPE, Note::FIELD_POST)
            ->willReturn(true);
        $accessChecker->method('checkEntityNameRead')
            ->with($recipient, 'Account')
            ->willReturn(true);
        $accessChecker->method('checkActorUserNameRead')
            ->with($recipient, 'actor-secret')
            ->willReturn(false);
        $accessChecker->expects($this->once())->method('clearCache');

        $note = $this->createNoteEntity([
            'id' => 'note-1',
            'type' => Note::TYPE_POST,
            'createdById' => 'rec-1',
            'parentType' => 'Account',
            'parentId' => 'acc-1',
        ], $entityManager);

        $service = new NotificationService(
            $entityManager,
            $actor,
            $streamService,
            $accessChecker,
        );

        $service->notifyNote($note, 'Like');

        $this->assertInstanceOf(Notification::class, $savedNotification);
        $data = $savedNotification->getData();
        $this->assertInstanceOf(stdClass::class, $data);
        $this->assertSame('Like', $data->type ?? null);
        $this->assertSame('Public Account', $data->entityName ?? null);
        $this->assertFalse(
            property_exists($data, 'userId'),
            'data->userId must not be written when actor is not readable by recipient.'
        );
        $this->assertFalse(
            property_exists($data, 'userName'),
            'data->userName must not be written when actor is not readable by recipient.'
        );
    }

    public function testNotifyNoteWritesActorUserIdAndUserNameWhenActorReadable(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $actor = $this->createUserMock('actor-visible', 'Visible Actor');
        $streamService = $this->createMock(StreamService::class);
        $accessChecker = $this->createMock(NotificationAccessChecker::class);

        $recipient = $this->createRecipientUser('rec-1');

        $savedNotification = null;
        $this->stubRepositories($entityManager, $recipient, $savedNotification);

        $accessChecker->expects($this->once())->method('checkNote')->willReturn(true);
        $accessChecker->method('getScopeForbiddenAttributeList')->willReturn([]);
        $accessChecker->method('checkFieldRead')
            ->with($recipient, Note::ENTITY_TYPE, Note::FIELD_POST)
            ->willReturn(true);
        $accessChecker->method('checkActorUserNameRead')
            ->with($recipient, 'actor-visible')
            ->willReturn(true);
        $accessChecker->expects($this->once())->method('clearCache');

        $note = $this->createNoteEntity([
            'id' => 'note-2',
            'type' => Note::TYPE_POST,
            'createdById' => 'rec-1',
        ], $entityManager);

        $service = new NotificationService(
            $entityManager,
            $actor,
            $streamService,
            $accessChecker,
        );

        $service->notifyNote($note, 'Like');

        $this->assertInstanceOf(Notification::class, $savedNotification);
        $data = $savedNotification->getData();
        $this->assertInstanceOf(stdClass::class, $data);
        $this->assertSame('Like', $data->type ?? null);
        $this->assertSame('actor-visible', $data->userId ?? null);
        $this->assertSame('Visible Actor', $data->userName ?? null);
    }

    public function testNotifyNotePreservesActorUserIdWhenRecordReadableButNameHidden(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $actor = $this->createUserMock('actor-id-only', 'Hidden Name Actor');
        $streamService = $this->createMock(StreamService::class);
        $accessChecker = $this->createMock(NotificationAccessChecker::class);

        $recipient = $this->createRecipientUser('rec-1');

        $savedNotification = null;
        $this->stubRepositories($entityManager, $recipient, $savedNotification);

        $accessChecker->expects($this->once())->method('checkNote')->willReturn(true);
        $accessChecker->method('getScopeForbiddenAttributeList')->willReturn([]);
        $accessChecker->method('checkFieldRead')
            ->with($recipient, Note::ENTITY_TYPE, Note::FIELD_POST)
            ->willReturn(true);
        $accessChecker->method('checkActorUserNameRead')
            ->with($recipient, 'actor-id-only')
            ->willReturn(false);
        $accessChecker->method('checkActorUserRecordRead')
            ->with($recipient, 'actor-id-only')
            ->willReturn(true);
        $accessChecker->expects($this->once())->method('clearCache');

        $note = $this->createNoteEntity([
            'id' => 'note-3',
            'type' => Note::TYPE_POST,
            'createdById' => 'rec-1',
        ], $entityManager);

        $service = new NotificationService(
            $entityManager,
            $actor,
            $streamService,
            $accessChecker,
        );

        $service->notifyNote($note, 'Like');

        $this->assertInstanceOf(Notification::class, $savedNotification);
        $data = $savedNotification->getData();
        $this->assertInstanceOf(stdClass::class, $data);
        $this->assertSame('Like', $data->type ?? null);
        $this->assertSame('actor-id-only', $data->userId ?? null);
        $this->assertFalse(
            property_exists($data, 'userName'),
            'data->userName must be omitted when actor name is hidden even though actor record is readable.'
        );
    }

    /**
     * @return User&MockObject
     */
    private function createUserMock(string $id, string $name): User
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn($id);
        $user->method('getName')->willReturn($name);

        return $user;
    }

    private function createRecipientUser(string $id): User
    {
        $user = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'type' => ['type' => 'varchar'],
                    'isActive' => ['type' => 'bool'],
                    'deleted' => ['type' => 'bool'],
                    'name' => ['type' => 'varchar'],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class),
        );

        $user->setMultiple([
            'id' => $id,
            'type' => User::TYPE_REGULAR,
            'isActive' => true,
            'deleted' => false,
            'name' => 'Recipient ' . $id,
        ]);

        return $user;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createNoteEntity(array $values, EntityManager $entityManager): Note
    {
        $note = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'type' => ['type' => 'varchar'],
                    'post' => ['type' => 'text'],
                    'parentType' => ['type' => 'varchar'],
                    'parentId' => ['type' => 'foreignId'],
                    'createdById' => ['type' => 'foreignId'],
                ],
                'relations' => [
                    'parent' => ['type' => 'belongsToParent'],
                ],
            ],
            $entityManager,
        );

        $note->setMultiple($values);

        return $note;
    }

    private function createGenericEntity(string $entityType, string $id, string $name): CoreEntity
    {
        $entity = new CoreEntity(
            $entityType,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'name' => ['type' => 'varchar'],
                ],
            ],
        );

        $entity->setMultiple([
            'id' => $id,
            'name' => $name,
        ]);

        return $entity;
    }

    /**
     * @param EntityManager&MockObject $entityManager
     */
    private function stubRepositories(
        EntityManager $entityManager,
        User $recipient,
        ?Notification &$savedNotification,
    ): void {
        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturn($recipient);

        $preferences = new Preferences(
            Preferences::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'reactionNotifications' => ['type' => 'bool'],
                    'reactionNotificationsNotFollowed' => ['type' => 'bool'],
                ],
            ],
        );
        $preferences->setMultiple([
            'id' => $recipient->getId(),
            'reactionNotifications' => true,
            'reactionNotificationsNotFollowed' => false,
        ]);

        /** @var RDBRepository<Preferences>&MockObject $prefRepo */
        $prefRepo = $this->createMock(RDBRepository::class);
        $prefRepo->method('getById')->willReturn($preferences);

        $valueAccessor = $this->createMock(ValueAccessor::class);
        $valueAccessorFactory = $this->createMock(ValueAccessorFactory::class);
        $valueAccessorFactory->method('create')->willReturn($valueAccessor);

        $newNotification = new Notification(
            Notification::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'type' => ['type' => 'varchar'],
                    'userId' => ['type' => 'foreignId'],
                    'relatedType' => ['type' => 'varchar'],
                    'relatedId' => ['type' => 'foreignId'],
                    'relatedParentType' => ['type' => 'varchar'],
                    'relatedParentId' => ['type' => 'foreignId'],
                    'data' => ['type' => 'jsonObject'],
                ],
                'relations' => [
                    'related' => ['type' => 'belongsToParent'],
                    'relatedParent' => ['type' => 'belongsToParent'],
                ],
            ],
            $entityManager,
            $valueAccessorFactory,
        );

        /** @var RDBRepository<Notification>&MockObject $notifRepo */
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('getNew')->willReturn($newNotification);

        $entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $class): mixed => match ($class) {
                User::class => $userRepo,
                Notification::class => $notifRepo,
                default => null,
            }
        );

        $entityManager->method('getRepositoryByClass')->willReturnCallback(
            static fn (string $class): mixed => match ($class) {
                Preferences::class => $prefRepo,
                default => null,
            }
        );

        $entityManager->method('saveEntity')->willReturnCallback(
            static function (mixed $entity) use (&$savedNotification): void {
                if ($entity instanceof Notification) {
                    $savedNotification = $entity;
                }
            }
        );
    }
}
