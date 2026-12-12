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

namespace tests\unit\Espo\Modules\Crm\Classes\Acl;

use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Entities\User;
use Espo\Modules\Crm\Classes\Acl\Call\AccessChecker as CallAccessChecker;
use Espo\Modules\Crm\Classes\Acl\Meeting\AccessChecker as MeetingAccessChecker;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ActivityAccessCheckerTest extends TestCase
{
    /**
     * @return array<string, array{class-string<CallAccessChecker|MeetingAccessChecker>, class-string<Call|Meeting>}>
     */
    public static function checkerProvider(): array
    {
        return [
            'Call' => [CallAccessChecker::class, Call::class],
            'Meeting' => [MeetingAccessChecker::class, Meeting::class],
        ];
    }

    /**
     * @param class-string<CallAccessChecker|MeetingAccessChecker> $checkerClass
     * @param class-string<Call|Meeting> $entityClass
     */
    #[DataProvider('checkerProvider')]
    public function testCheckEntityStreamGrantsInvitedUserWhenReadAllAndStreamTeam(
        string $checkerClass,
        string $entityClass,
    ): void {
        [$checker, $defaultChecker, $user, $entity] = $this->createFixture($checkerClass, $entityClass);

        $data = ScopeData::fromRaw((object) [
            Table::ACTION_READ => Table::LEVEL_ALL,
            Table::ACTION_STREAM => Table::LEVEL_TEAM,
        ]);

        $defaultChecker->expects($this->once())
            ->method('checkEntityStream')
            ->with($user, $entity, $data)
            ->willReturn(false);

        $entity->expects($this->once())
            ->method('hasLinkMultipleId')
            ->with('users', 'user-1')
            ->willReturn(true);

        $this->assertTrue($checker->checkEntityStream($user, $entity, $data));
    }

    /**
     * @param class-string<CallAccessChecker|MeetingAccessChecker> $checkerClass
     * @param class-string<Call|Meeting> $entityClass
     */
    #[DataProvider('checkerProvider')]
    public function testCheckEntityStreamDeniesNonInvitedUserWhenReadAllAndStreamTeam(
        string $checkerClass,
        string $entityClass,
    ): void {
        [$checker, $defaultChecker, $user, $entity] = $this->createFixture($checkerClass, $entityClass);

        $data = ScopeData::fromRaw((object) [
            Table::ACTION_READ => Table::LEVEL_ALL,
            Table::ACTION_STREAM => Table::LEVEL_TEAM,
        ]);

        $defaultChecker->expects($this->once())
            ->method('checkEntityStream')
            ->with($user, $entity, $data)
            ->willReturn(false);

        $entity->expects($this->once())
            ->method('hasLinkMultipleId')
            ->with('users', 'user-1')
            ->willReturn(false);

        $this->assertFalse($checker->checkEntityStream($user, $entity, $data));
    }

    /**
     * @param class-string<CallAccessChecker|MeetingAccessChecker> $checkerClass
     * @param class-string<Call|Meeting> $entityClass
     */
    #[DataProvider('checkerProvider')]
    public function testCheckEntityStreamDeniesInvitedUserWhenReadTeamAndStreamNo(
        string $checkerClass,
        string $entityClass,
    ): void {
        [$checker, $defaultChecker, $user, $entity] = $this->createFixture($checkerClass, $entityClass);

        $data = ScopeData::fromRaw((object) [
            Table::ACTION_READ => Table::LEVEL_TEAM,
            Table::ACTION_STREAM => Table::LEVEL_NO,
        ]);

        $defaultChecker->expects($this->once())
            ->method('checkEntityStream')
            ->with($user, $entity, $data)
            ->willReturn(false);

        $entity->expects($this->never())
            ->method('hasLinkMultipleId');

        $this->assertFalse($checker->checkEntityStream($user, $entity, $data));
    }

    /**
     * @param class-string<CallAccessChecker|MeetingAccessChecker> $checkerClass
     * @param class-string<Call|Meeting> $entityClass
     */
    #[DataProvider('checkerProvider')]
    public function testCheckEntityStreamGrantsInvitedUserWhenReadNoAndStreamOwn(
        string $checkerClass,
        string $entityClass,
    ): void {
        [$checker, $defaultChecker, $user, $entity] = $this->createFixture($checkerClass, $entityClass);

        $data = ScopeData::fromRaw((object) [
            Table::ACTION_READ => Table::LEVEL_NO,
            Table::ACTION_STREAM => Table::LEVEL_OWN,
        ]);

        $defaultChecker->expects($this->once())
            ->method('checkEntityStream')
            ->with($user, $entity, $data)
            ->willReturn(false);

        $entity->expects($this->once())
            ->method('hasLinkMultipleId')
            ->with('users', 'user-1')
            ->willReturn(true);

        $this->assertTrue($checker->checkEntityStream($user, $entity, $data));
    }

    /**
     * @param class-string<CallAccessChecker|MeetingAccessChecker> $checkerClass
     * @param class-string<Call|Meeting> $entityClass
     */
    #[DataProvider('checkerProvider')]
    public function testCheckEntityStreamReturnsTrueImmediatelyWhenDefaultCheckerAllows(
        string $checkerClass,
        string $entityClass,
    ): void {
        [$checker, $defaultChecker, $user, $entity] = $this->createFixture($checkerClass, $entityClass);

        $data = ScopeData::fromRaw((object) [
            Table::ACTION_READ => Table::LEVEL_ALL,
            Table::ACTION_STREAM => Table::LEVEL_ALL,
        ]);

        $defaultChecker->expects($this->once())
            ->method('checkEntityStream')
            ->with($user, $entity, $data)
            ->willReturn(true);

        $entity->expects($this->never())->method('hasLinkMultipleId');

        $this->assertTrue($checker->checkEntityStream($user, $entity, $data));
    }

    /**
     * @param class-string<CallAccessChecker|MeetingAccessChecker> $checkerClass
     * @param class-string<Call|Meeting> $entityClass
     */
    #[DataProvider('checkerProvider')]
    public function testCheckEntityReadGrantsInvitedUserOnTeamAndDeniesOnNo(
        string $checkerClass,
        string $entityClass,
    ): void {
        [$checker, $defaultChecker, $user, $entity] = $this->createFixture($checkerClass, $entityClass);

        $teamData = ScopeData::fromRaw((object) [
            Table::ACTION_READ => Table::LEVEL_TEAM,
            Table::ACTION_STREAM => Table::LEVEL_NO,
        ]);

        $noData = ScopeData::fromRaw((object) [
            Table::ACTION_READ => Table::LEVEL_NO,
            Table::ACTION_STREAM => Table::LEVEL_TEAM,
        ]);

        $defaultChecker->method('checkEntityRead')->willReturn(false);
        $entity->expects($this->once())
            ->method('hasLinkMultipleId')
            ->with('users', 'user-1')
            ->willReturn(true);

        $this->assertTrue($checker->checkEntityRead($user, $entity, $teamData));
        $this->assertFalse($checker->checkEntityRead($user, $entity, $noData));
    }

    /**
     * @param class-string<CallAccessChecker|MeetingAccessChecker> $checkerClass
     * @param class-string<Call|Meeting> $entityClass
     * @return array{
     *     CallAccessChecker|MeetingAccessChecker,
     *     DefaultAccessChecker&MockObject,
     *     User&MockObject,
     *     (Call|Meeting)&MockObject,
     * }
     */
    private function createFixture(string $checkerClass, string $entityClass): array
    {
        /** @var DefaultAccessChecker&MockObject $defaultChecker */
        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        /** @var User&MockObject $user */
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        /** @var (Call|Meeting)&MockObject $entity */
        $entity = $this->createMock($entityClass);

        $checker = new $checkerClass($defaultChecker);

        return [$checker, $defaultChecker, $user, $entity];
    }
}
