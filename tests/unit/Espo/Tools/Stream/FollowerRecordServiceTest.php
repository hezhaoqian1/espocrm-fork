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
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\Repository;
use Espo\Tools\Stream\Api\DeleteFollowers;
use Espo\Tools\Stream\Api\GetFollowers;
use Espo\Tools\Stream\Api\PostFollowers;
use Espo\Tools\Stream\FollowerRecordService;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class FollowerRecordServiceTest extends TestCase
{
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var User&MockObject */
    private User $caller;
    /** @var Acl&MockObject */
    private Acl $acl;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var StreamService&MockObject */
    private StreamService $streamService;
    /** @var RDBRepository<User>&MockObject */
    private RDBRepository $userRepository;
    /** @var RDBRepository<Entity>&MockObject */
    private RDBRepository $entityRepository;
    private FollowerRecordService $service;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->caller = $this->createMock(User::class);
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->streamService = $this->createMock(StreamService::class);

        /** @var RDBRepository<User>&MockObject $userRepository */
        $userRepository = $this->createMock(RDBRepository::class);
        $this->userRepository = $userRepository;

        /** @var RDBRepository<Entity>&MockObject $entityRepository */
        $entityRepository = $this->createMock(RDBRepository::class);
        $this->entityRepository = $entityRepository;

        $this->caller->method('getId')->willReturn('caller-1');

        $this->service = new FollowerRecordService(
            $this->entityManager,
            $this->caller,
            $this->acl,
            $this->metadata,
            $this->streamService,
        );
    }

    public function testFindRejectsPortalCallerBeforeCheckingAclOrDb(): void
    {
        $this->caller->method('isPortal')->willReturn(true);

        $this->acl->expects($this->never())->method('tryCheck');
        $this->entityManager->expects($this->never())->method('hasRepository');
        $this->streamService->expects($this->never())->method('findEntityFollowers');

        $this->expectException(Forbidden::class);

        $this->service->find('Account', 'acc-1', SearchParams::create());
    }

    public function testLinkRejectsPortalCallerBeforeCheckingAclOrDb(): void
    {
        $this->caller->method('isPortal')->willReturn(true);

        $this->acl->expects($this->never())->method('tryCheck');
        $this->entityManager->expects($this->never())->method('hasRepository');
        $this->streamService->expects($this->never())->method('followEntity');

        $this->expectException(Forbidden::class);

        $this->service->link('Account', 'acc-1', 'user-2');
    }

    public function testUnlinkRejectsPortalCallerBeforeCheckingAclOrDb(): void
    {
        $this->caller->method('isPortal')->willReturn(true);

        $this->acl->expects($this->never())->method('tryCheck');
        $this->entityManager->expects($this->never())->method('hasRepository');
        $this->streamService->expects($this->never())->method('unfollowEntity');

        $this->expectException(Forbidden::class);

        $this->service->unlink('Account', 'acc-1', 'user-2');
    }

    public function testFindRejectsWhenScopeHasReadButNoStreamWithoutQueryingDb(): void
    {
        $this->caller->method('isPortal')->willReturn(false);

        $this->acl->method('tryCheck')
            ->willReturnMap([
                ['Account', Table::ACTION_READ, true],
                ['Account', Table::ACTION_STREAM, false],
            ]);

        $this->entityManager->expects($this->never())->method('hasRepository');
        $this->entityManager->expects($this->never())->method('getRepository');
        $this->streamService->expects($this->never())->method('findEntityFollowers');

        $this->expectException(Forbidden::class);

        $this->service->find('Account', 'acc-1', SearchParams::create());
    }

    public function testFindRejectsWhenEntityHasReadButNoStream(): void
    {
        $this->caller->method('isPortal')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $this->allowStreamMetadata('Account');
        $this->mockEntityLoad('Account', 'acc-1', $entity);

        $this->acl->method('tryCheck')
            ->willReturnMap([
                ['Account', Table::ACTION_READ, true],
                ['Account', Table::ACTION_STREAM, true],
                [$entity, Table::ACTION_READ, true],
                [$entity, Table::ACTION_STREAM, false],
            ]);

        $this->streamService->expects($this->never())->method('findEntityFollowers');

        $this->expectException(Forbidden::class);

        $this->service->find('Account', 'acc-1', SearchParams::create());
    }

    public function testFindThrowsNotFoundWhenScopeHasNoStreamMetadata(): void
    {
        $this->caller->method('isPortal')->willReturn(false);
        $this->acl->method('tryCheck')->willReturn(true);
        $this->metadata->method('get')->with(['scopes', 'TargetList', 'stream'])->willReturn(false);

        $this->entityManager->expects($this->never())->method('hasRepository');

        $this->expectException(NotFound::class);

        $this->service->find('TargetList', 'tl-1', SearchParams::create());
    }

    public function testFindThrowsNotFoundWithoutCrashWhenRepositoryMissing(): void
    {
        $this->caller->method('isPortal')->willReturn(false);
        $this->acl->method('tryCheck')->willReturn(true);
        $this->allowStreamMetadata('MissingEntity');

        $this->entityManager->expects($this->once())
            ->method('hasRepository')
            ->with('MissingEntity')
            ->willReturn(false);
        $this->entityManager->expects($this->never())->method('getRepository');

        $this->expectException(NotFound::class);

        $this->service->find('MissingEntity', 'id-1', SearchParams::create());
    }

    public function testFindThrowsNotFoundWithoutCrashWhenRepositoryIsNotRdb(): void
    {
        $this->caller->method('isPortal')->willReturn(false);
        $this->acl->method('tryCheck')->willReturn(true);
        $this->allowStreamMetadata('Preferences');

        /** @var Repository<Entity>&MockObject $nonRdbRepo */
        $nonRdbRepo = $this->createMock(Repository::class);
        $nonRdbRepo->expects($this->never())->method('getById');

        $this->entityManager->expects($this->once())
            ->method('hasRepository')
            ->with('Preferences')
            ->willReturn(true);
        $this->entityManager->expects($this->once())
            ->method('getRepository')
            ->with('Preferences')
            ->willReturn($nonRdbRepo);

        $this->expectException(NotFound::class);

        $this->service->find('Preferences', 'caller-1', SearchParams::create());
    }

    public function testFindSucceedsWhenReadAndStreamGranted(): void
    {
        $this->caller->method('isPortal')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $params = SearchParams::create();
        /** @var EntityCollection<User> $entityCollection */
        $entityCollection = new EntityCollection([], User::ENTITY_TYPE);
        $expected = RecordCollection::create($entityCollection, 0);

        $this->allowStreamMetadata('Account');
        $this->mockEntityLoad('Account', 'acc-1', $entity);

        $this->acl->method('tryCheck')
            ->willReturnMap([
                ['Account', Table::ACTION_READ, true],
                ['Account', Table::ACTION_STREAM, true],
                [$entity, Table::ACTION_READ, true],
                [$entity, Table::ACTION_STREAM, true],
            ]);

        $this->streamService->expects($this->once())
            ->method('findEntityFollowers')
            ->with($entity, $params)
            ->willReturn($expected);

        $result = $this->service->find('Account', 'acc-1', $params);

        $this->assertSame($expected, $result);
    }

    public function testLinkRejectsEditAllStreamNoBeforeQueryingDb(): void
    {
        $this->caller->method('isPortal')->willReturn(false);

        $this->acl->method('tryCheck')
            ->willReturnMap([
                ['Account', Table::ACTION_EDIT, true],
                ['Account', Table::ACTION_STREAM, false],
            ]);

        $this->entityManager->expects($this->never())->method('hasRepository');
        $this->entityManager->expects($this->never())->method('getRepository');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->streamService->expects($this->never())->method('followEntity');

        $this->expectException(Forbidden::class);

        $this->service->link('Account', 'non-existent-id', 'user-2');
    }

    public function testUnlinkRejectsEditAllStreamNoBeforeQueryingDb(): void
    {
        $this->caller->method('isPortal')->willReturn(false);

        $this->acl->method('tryCheck')
            ->willReturnMap([
                ['Account', Table::ACTION_EDIT, true],
                ['Account', Table::ACTION_STREAM, false],
            ]);

        $this->entityManager->expects($this->never())->method('hasRepository');
        $this->entityManager->expects($this->never())->method('getRepository');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->streamService->expects($this->never())->method('unfollowEntity');

        $this->expectException(Forbidden::class);

        $this->service->unlink('Account', 'non-existent-id', 'user-2');
    }

    public function testLinkThrowsNotFoundWithoutCrashWhenRepositoryIsNotRdb(): void
    {
        $this->caller->method('isPortal')->willReturn(false);
        $this->acl->method('tryCheck')->willReturn(true);
        $this->allowStreamMetadata('Preferences');

        /** @var Repository<Entity>&MockObject $nonRdbRepo */
        $nonRdbRepo = $this->createMock(Repository::class);
        $nonRdbRepo->expects($this->never())->method('getById');

        $this->entityManager->method('hasRepository')->with('Preferences')->willReturn(true);
        $this->entityManager->method('getRepository')->with('Preferences')->willReturn($nonRdbRepo);

        $this->expectException(NotFound::class);

        $this->service->link('Preferences', 'id-1', 'caller-1');
    }

    public function testLinkRejectsOtherUserBeforeUserDbQueryWhenFollowerManagementAndPortalAreNo(): void
    {
        $this->caller->method('isPortal')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $this->allowEditableStreamEntity('Account', 'acc-1', $entity);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_NO],
                [Permission::PORTAL, Table::LEVEL_NO],
            ]);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->streamService->expects($this->never())->method('followEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("No 'followerManagement' permission.");

        $this->service->link('Account', 'acc-1', 'portal-target-1');
    }

    public function testUnlinkRejectsOtherUserBeforeUserDbQueryWhenFollowerManagementAndPortalAreNo(): void
    {
        $this->caller->method('isPortal')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $this->allowEditableStreamEntity('Account', 'acc-1', $entity);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_NO],
                [Permission::PORTAL, Table::LEVEL_NO],
            ]);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->streamService->expects($this->never())->method('unfollowEntity');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("No 'followerManagement' permission.");

        $this->service->unlink('Account', 'acc-1', 'portal-target-1');
    }

    public function testLinkAndUnlinkAllowSelfWhenFollowerManagementIsNo(): void
    {
        $this->caller->method('isPortal')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $selfTarget = $this->createTargetUser('caller-1', isPortal: false);

        $this->allowEditableStreamEntity('Account', 'acc-1', $entity, ['caller-1' => true]);
        $this->mockUserLookup('caller-1', $selfTarget);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_NO],
                [Permission::PORTAL, Table::LEVEL_NO],
            ]);

        $this->streamService->expects($this->once())
            ->method('followEntity')
            ->with($entity, 'caller-1')
            ->willReturn(true);

        $this->streamService->expects($this->once())
            ->method('unfollowEntity')
            ->with($entity, 'caller-1')
            ->willReturn(true);

        $this->service->link('Account', 'acc-1', 'caller-1');
        $this->service->unlink('Account', 'acc-1', 'caller-1');
    }

    public function testLinkAndUnlinkAllowActivePortalTargetWhenFollowerManagementIsNoAndUserReadAllowed(): void
    {
        $this->caller->method('isPortal')->willReturn(false);
        $this->caller->method('isEffectiveAdmin')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $portalTarget = $this->createTargetUser('portal-1', isPortal: true, isActive: true);

        // Role has User.read enabled (User\AccessChecker::checkEntityRead returns true for active portal when portalPermission=yes).
        $this->allowEditableStreamEntity('Account', 'acc-1', $entity, ['portal-1' => true]);
        $this->mockUserLookup('portal-1', $portalTarget);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_NO],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);

        $this->streamService->expects($this->once())
            ->method('followEntity')
            ->with($entity, 'portal-1')
            ->willReturn(true);

        $this->streamService->expects($this->once())
            ->method('unfollowEntity')
            ->with($entity, 'portal-1')
            ->willReturn(true);

        $this->service->link('Account', 'acc-1', 'portal-1');
        $this->service->unlink('Account', 'acc-1', 'portal-1');
    }

    public function testLinkAndUnlinkRejectActivePortalTargetWhenUserScopeReadDenied(): void
    {
        $this->caller->method('isPortal')->willReturn(false);
        $this->caller->method('isEffectiveAdmin')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $portalTarget = $this->createTargetUser('portal-1', isPortal: true, isActive: true);

        // User scope read is disabled (tryCheck returns false): MUST NOT bypass User read ACL or leak userName via follow().
        $this->allowEditableStreamEntity('Account', 'acc-1', $entity, ['portal-1' => false]);
        $this->mockUserLookup('portal-1', $portalTarget);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_NO],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);

        $this->streamService->expects($this->never())->method('followEntity');
        $this->streamService->expects($this->never())->method('unfollowEntity');

        $this->assertSame(
            'No access to user.',
            $this->captureForbidden(fn () => $this->service->link('Account', 'acc-1', 'portal-1'))->getMessage()
        );
        $this->assertSame(
            'No access to user.',
            $this->captureForbidden(fn () => $this->service->unlink('Account', 'acc-1', 'portal-1'))->getMessage()
        );
    }

    public function testFollowErrorRedactsUserNameWhenUserNameFieldIsForbidden(): void
    {
        $this->caller->method('isPortal')->willReturn(false);
        $this->caller->method('isEffectiveAdmin')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $target = $this->createTargetUser('u-secret', isPortal: false, isActive: true);

        $this->allowEditableStreamEntity('Account', 'acc-1', $entity, ['u-secret' => true]);
        $this->mockUserLookup('u-secret', $target);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);
        $this->acl->method('checkUserPermission')
            ->with($target, Permission::FOLLOWER_MANAGEMENT)
            ->willReturn(true);
        $this->acl->method('checkField')
            ->with(User::ENTITY_TYPE, User::FIELD_USER_NAME)
            ->willReturn(false);
        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(User::ENTITY_TYPE)
            ->willReturn([]);

        $this->streamService->expects($this->once())
            ->method('followEntity')
            ->with($entity, 'u-secret')
            ->willReturn(false);

        $err = $this->captureForbidden(fn () => $this->service->link('Account', 'acc-1', 'u-secret'));
        $body = json_decode((string) $err->getBody(), true);

        $this->assertIsArray($body);
        $this->assertSame('', $body['messageTranslation']['data']['userName'] ?? null);
    }

    public function testLinkAndUnlinkMultipleLoadEntityOnceAndAvoidPartialWriteOn403(): void
    {
        $this->caller->method('isPortal')->willReturn(false);
        $this->caller->method('isEffectiveAdmin')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $validTarget = $this->createTargetUser('u-valid', isPortal: false, isActive: true);
        $forbiddenTarget = $this->createTargetUser('u-forbidden', isPortal: false, isActive: true);

        $this->allowStreamMetadata('Account');
        $this->entityManager->method('hasRepository')->with('Account')->willReturn(true);
        $this->entityManager->method('getRepository')->with('Account')->willReturn($this->entityRepository);
        // Must load the target entity only ONCE per batch call (twice across linkMultiple + unlinkMultiple).
        $this->entityRepository->expects($this->exactly(2))
            ->method('getById')
            ->with('acc-1')
            ->willReturn($entity);

        $this->acl->method('tryCheck')
            ->willReturnCallback(
                static function (mixed $subject, ?string $action = null) use ($entity): bool {
                    if ($subject === 'Account' || $subject === $entity) {
                        return in_array($action, [Table::ACTION_EDIT, Table::ACTION_STREAM], true);
                    }

                    if ($subject instanceof User && $action === Table::ACTION_READ) {
                        return $subject->getId() === 'u-valid';
                    }

                    return false;
                }
            );

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($this->userRepository);

        $this->userRepository->method('getById')
            ->willReturnMap([
                ['u-valid', $validTarget],
                ['u-forbidden', $forbiddenTarget],
            ]);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);
        $this->acl->method('checkUserPermission')
            ->with($validTarget, Permission::FOLLOWER_MANAGEMENT)
            ->willReturn(true);

        $this->streamService->expects($this->never())->method('followEntity');
        $this->streamService->expects($this->never())->method('unfollowEntity');

        $this->assertSame(
            'No access to user.',
            $this->captureForbidden(
                fn () => $this->service->linkMultiple('Account', 'acc-1', ['u-valid', 'u-valid', 'u-forbidden'])
            )->getMessage()
        );
        $this->assertSame(
            'No access to user.',
            $this->captureForbidden(
                fn () => $this->service->unlinkMultiple('Account', 'acc-1', ['u-valid', 'u-valid', 'u-forbidden'])
            )->getMessage()
        );
    }

    public function testLinkAndUnlinkRejectInactivePortalTargetForNonAdminWithUniformMessage(): void
    {
        $this->caller->method('isPortal')->willReturn(false);
        $this->caller->method('isEffectiveAdmin')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $inactivePortal = $this->createTargetUser('portal-inactive', isPortal: true, isActive: false);

        $this->allowEditableStreamEntity('Account', 'acc-1', $entity, ['portal-inactive' => true]);
        $this->mockUserLookup('portal-inactive', $inactivePortal);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);

        $this->streamService->expects($this->never())->method('followEntity');
        $this->streamService->expects($this->never())->method('unfollowEntity');

        $this->assertSame(
            'No access to user.',
            $this->captureForbidden(fn () => $this->service->link('Account', 'acc-1', 'portal-inactive'))->getMessage()
        );
        $this->assertSame(
            'No access to user.',
            $this->captureForbidden(fn () => $this->service->unlink('Account', 'acc-1', 'portal-inactive'))->getMessage()
        );
    }

    public function testLinkAndUnlinkRejectRegularUserWhenFollowerManagementIsNoAndPortalPermissionIsYes(): void
    {
        $this->caller->method('isPortal')->willReturn(false);
        $this->caller->method('isEffectiveAdmin')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $regularTarget = $this->createTargetUser('regular-1', isPortal: false, isActive: true);

        $this->allowEditableStreamEntity('Account', 'acc-1', $entity, ['regular-1' => true]);
        $this->mockUserLookup('regular-1', $regularTarget);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_NO],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);

        $this->streamService->expects($this->never())->method('followEntity');
        $this->streamService->expects($this->never())->method('unfollowEntity');

        $this->assertSame(
            'No access to user.',
            $this->captureForbidden(fn () => $this->service->link('Account', 'acc-1', 'regular-1'))->getMessage()
        );
        $this->assertSame(
            'No access to user.',
            $this->captureForbidden(fn () => $this->service->unlink('Account', 'acc-1', 'regular-1'))->getMessage()
        );
    }

    public function testLinkAndUnlinkAllowActivePortalTargetWithAllFollowerManagementAndPortalPermission(): void
    {
        $this->caller->method('isPortal')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $portalTarget = $this->createTargetUser('portal-1', isPortal: true);

        $this->allowEditableStreamEntity('Account', 'acc-1', $entity, ['portal-1' => true]);
        $this->mockUserLookup('portal-1', $portalTarget);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);

        $this->streamService->expects($this->once())
            ->method('followEntity')
            ->with($entity, 'portal-1')
            ->willReturn(true);

        $this->streamService->expects($this->once())
            ->method('unfollowEntity')
            ->with($entity, 'portal-1')
            ->willReturn(true);

        $this->service->link('Account', 'acc-1', 'portal-1');
        $this->service->unlink('Account', 'acc-1', 'portal-1');
    }

    public function testUniformForbiddenMessageEliminatesUserExistenceAndTypeOracle(): void
    {
        $this->caller->method('isPortal')->willReturn(false);
        $this->caller->method('isEffectiveAdmin')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $deniedReadRegular = $this->createTargetUser('u-denied-read', isPortal: false, isActive: true);
        $deniedFmRegular = $this->createTargetUser('u-denied-fm', isPortal: false, isActive: true);
        $inactivePortal = $this->createTargetUser('u-portal-inactive', isPortal: true, isActive: false);

        $this->allowEditableStreamEntity('Account', 'acc-1', $entity, [
            'u-denied-read' => false,
            'u-denied-fm' => true,
            'u-portal-inactive' => true,
        ]);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($this->userRepository);

        $this->userRepository->method('getById')
            ->willReturnMap([
                ['u-missing', null],
                ['u-denied-read', $deniedReadRegular],
                ['u-denied-fm', $deniedFmRegular],
                ['u-portal-inactive', $inactivePortal],
            ]);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_TEAM],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);

        $this->acl->method('checkUserPermission')
            ->with($deniedFmRegular, Permission::FOLLOWER_MANAGEMENT)
            ->willReturn(false);

        $this->streamService->expects($this->never())->method('followEntity');
        $this->streamService->expects($this->never())->method('unfollowEntity');

        $targetIds = [
            'u-missing',
            'u-denied-read',
            'u-denied-fm',
            'u-portal-inactive',
        ];

        $messages = [];

        foreach ($targetIds as $targetId) {
            $messages[] = $this->captureForbidden(
                fn () => $this->service->link('Account', 'acc-1', $targetId)
            )->getMessage();

            $messages[] = $this->captureForbidden(
                fn () => $this->service->unlink('Account', 'acc-1', $targetId)
            )->getMessage();
        }

        $this->assertSame(['No access to user.'], array_values(array_unique($messages)));
    }

    public function testPortalTargetWithPortalPermissionNoReturnsSameUniformForbidden(): void
    {
        $this->caller->method('isPortal')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $activePortal = $this->createTargetUser('u-portal-active', isPortal: true);

        // Even if tryCheck were somehow true, explicit portalPermission check blocks it with uniform message.
        $this->allowEditableStreamEntity('Account', 'acc-1', $entity, ['u-portal-active' => true]);
        $this->mockUserLookup('u-portal-active', $activePortal);

        $this->acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_NO],
            ]);

        $this->streamService->expects($this->never())->method('followEntity');
        $this->streamService->expects($this->never())->method('unfollowEntity');

        $this->assertSame(
            'No access to user.',
            $this->captureForbidden(fn () => $this->service->link('Account', 'acc-1', 'u-portal-active'))->getMessage()
        );
        $this->assertSame(
            'No access to user.',
            $this->captureForbidden(fn () => $this->service->unlink('Account', 'acc-1', 'u-portal-active'))->getMessage()
        );
    }

    public function testApiActionsRejectPortalCallerBeforeAclOrService(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);

        $followerService = $this->createMock(FollowerRecordService::class);
        $followerService->expects($this->never())->method('find');
        $followerService->expects($this->never())->method('link');
        $followerService->expects($this->never())->method('linkMultiple');
        $followerService->expects($this->never())->method('unlink');
        $followerService->expects($this->never())->method('unlinkMultiple');

        $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
        $searchParamsFetcher->expects($this->never())->method('fetch');

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('tryCheck');

        $request = $this->createApiRequest('Account', 'acc-1', (object) ['id' => 'u-1']);

        $getAction = new GetFollowers($followerService, $searchParamsFetcher, $acl, $portalUser);
        $postAction = new PostFollowers($followerService, $acl, $portalUser);
        $deleteAction = new DeleteFollowers($followerService, $acl, $portalUser);

        $this->captureForbidden(fn () => $getAction->process($request));
        $this->captureForbidden(fn () => $postAction->process($request));
        $this->captureForbidden(fn () => $deleteAction->process($request));
    }

    public function testApiActionsEnforceStreamScopeAclBeforeServiceOrBodyParsing(): void
    {
        $internalUser = $this->createMock(User::class);
        $internalUser->method('isPortal')->willReturn(false);

        $followerService = $this->createMock(FollowerRecordService::class);
        $followerService->expects($this->never())->method('find');
        $followerService->expects($this->never())->method('link');
        $followerService->expects($this->never())->method('linkMultiple');
        $followerService->expects($this->never())->method('unlink');
        $followerService->expects($this->never())->method('unlinkMultiple');

        $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
        $searchParamsFetcher->expects($this->never())->method('fetch');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnMap([
                ['Account', Table::ACTION_READ, true],
                ['Account', Table::ACTION_EDIT, true],
                ['Account', Table::ACTION_STREAM, false],
            ]);

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')
            ->willReturnMap([
                ['entityType', 'Account'],
                ['id', 'acc-1'],
            ]);
        $request->expects($this->never())->method('getParsedBody');

        $getAction = new GetFollowers($followerService, $searchParamsFetcher, $acl, $internalUser);
        $postAction = new PostFollowers($followerService, $acl, $internalUser);
        $deleteAction = new DeleteFollowers($followerService, $acl, $internalUser);

        $this->captureForbidden(fn () => $getAction->process($request));
        $this->captureForbidden(fn () => $postAction->process($request));
        $this->captureForbidden(fn () => $deleteAction->process($request));
    }

    public function testPostAndDeleteFollowersRejectEmptyStringUserIdWithBadRequest(): void
    {
        $internalUser = $this->createMock(User::class);
        $internalUser->method('isPortal')->willReturn(false);

        $followerService = $this->createMock(FollowerRecordService::class);
        $followerService->expects($this->never())->method('link');
        $followerService->expects($this->never())->method('linkMultiple');
        $followerService->expects($this->never())->method('unlink');
        $followerService->expects($this->never())->method('unlinkMultiple');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);

        $postAction = new PostFollowers($followerService, $acl, $internalUser);
        $deleteAction = new DeleteFollowers($followerService, $acl, $internalUser);

        foreach ([(object) ['id' => ''], (object) ['ids' => ['']]] as $payload) {
            $request = $this->createApiRequest('Account', 'acc-1', $payload);

            try {
                $postAction->process($request);
                $this->fail('Expected BadRequest for PostFollowers empty userId.');
            } catch (\Espo\Core\Exceptions\BadRequest $e) {
                $this->assertSame('Bad id item.', $e->getMessage());
            }

            try {
                $deleteAction->process($request);
                $this->fail('Expected BadRequest for DeleteFollowers empty userId.');
            } catch (\Espo\Core\Exceptions\BadRequest $e) {
                $this->assertSame('Bad id item.', $e->getMessage());
            }
        }
    }

    private function allowStreamMetadata(string $entityType): void
    {
        $this->metadata->method('get')
            ->with(['scopes', $entityType, 'stream'])
            ->willReturn(true);
    }

    private function mockEntityLoad(string $entityType, string $id, ?Entity $entity): void
    {
        $this->entityManager->method('hasRepository')->with($entityType)->willReturn(true);
        $this->entityManager->method('getRepository')->with($entityType)->willReturn($this->entityRepository);
        $this->entityRepository->method('getById')->with($id)->willReturn($entity);
    }

    /**
     * @param array<string, bool> $userReadById
     */
    private function allowEditableStreamEntity(
        string $entityType,
        string $id,
        Entity $entity,
        array $userReadById = [],
    ): void {
        $this->allowStreamMetadata($entityType);
        $this->mockEntityLoad($entityType, $id, $entity);

        $this->acl->method('tryCheck')
            ->willReturnCallback(
                static function (mixed $subject, ?string $action = null) use ($entityType, $entity, $userReadById): bool {
                    if ($subject === $entityType) {
                        return in_array($action, [Table::ACTION_EDIT, Table::ACTION_STREAM], true);
                    }

                    if ($subject === $entity) {
                        return in_array($action, [Table::ACTION_EDIT, Table::ACTION_STREAM], true);
                    }

                    if ($subject instanceof User && $action === Table::ACTION_READ) {
                        return $userReadById[$subject->getId()] ?? false;
                    }

                    return false;
                }
            );
    }

    private function mockUserLookup(string $userId, ?User $user): void
    {
        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($this->userRepository);

        $this->userRepository->method('getById')
            ->with($userId)
            ->willReturn($user);
    }

    /**
     * @return User&MockObject
     */
    private function createTargetUser(string $id, bool $isPortal, bool $isActive = true): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isActive')->willReturn($isActive);
        $user->method('getUserName')->willReturn($id);

        return $user;
    }

    private function createApiRequest(?string $entityType, ?string $id, stdClass $body): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')
            ->willReturnMap([
                ['entityType', $entityType],
                ['id', $id],
            ]);
        $request->method('getParsedBody')->willReturn($body);

        return $request;
    }

    private function captureForbidden(callable $callback): Forbidden
    {
        try {
            $callback();
        } catch (Forbidden $e) {
            $this->addToAssertionCount(1);

            return $e;
        }

        $this->fail('Expected Forbidden exception, but none was thrown.');
    }
}
