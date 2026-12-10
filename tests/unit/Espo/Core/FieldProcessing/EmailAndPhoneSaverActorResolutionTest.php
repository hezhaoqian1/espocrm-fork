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

namespace tests\unit\Espo\Core\FieldProcessing;

use Espo\Core\ApplicationState;
use Espo\Core\FieldProcessing\EmailAddress\AccessChecker as EmailAccessChecker;
use Espo\Core\FieldProcessing\EmailAddress\Loader as EmailLoader;
use Espo\Core\FieldProcessing\EmailAddress\Saver as EmailSaver;
use Espo\Core\FieldProcessing\PhoneNumber\AccessChecker as PhoneAccessChecker;
use Espo\Core\FieldProcessing\PhoneNumber\Loader as PhoneLoader;
use Espo\Core\FieldProcessing\PhoneNumber\Saver as PhoneSaver;
use Espo\Core\FieldProcessing\Saver\Params;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Repository\RDBRepository;
use Espo\Entities\User;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class EmailAndPhoneSaverActorResolutionTest extends TestCase
{
    public function testEmailSaverDoesNotCacheStaleAdminOrAcceptInactiveActor(): void
    {
        $adminUser = $this->createMock(User::class);
        $adminUser->method('isSystem')->willReturn(false);
        $adminUser->method('isActive')->willReturn(true);

        $demotedUser = $this->createMock(User::class);
        $demotedUser->method('isSystem')->willReturn(false);
        $demotedUser->method('isActive')->willReturn(true);

        $deactivatedUser = $this->createMock(User::class);
        $deactivatedUser->method('isSystem')->willReturn(false);
        $deactivatedUser->method('isActive')->willReturn(false);

        $userRepo = $this->createMock(RDBRepository::class);
        // Must query DB fresh every time MODIFIED_BY_ID differs from ApplicationState user (no stale singleton cache!)
        $userRepo->expects($this->exactly(3))
            ->method('getById')
            ->with('u-worker-1')
            ->willReturnOnConsecutiveCalls($adminUser, $demotedUser, $deactivatedUser);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('hasUser')->willReturn(true);
        $appState->method('getUserId')->willReturn('system');

        $saver = new EmailSaver(
            $em,
            $appState,
            $this->createMock(EmailAccessChecker::class),
            $this->createMock(EmailLoader::class),
        );

        $resolve = new ReflectionMethod($saver, 'resolveUser');
        $params = Params::create()->withRawOptions([SaveOption::MODIFIED_BY_ID => 'u-worker-1']);

        $this->assertSame($adminUser, $resolve->invoke($saver, $params));
        $this->assertSame(
            $demotedUser,
            $resolve->invoke($saver, $params),
            'EmailAddress\Saver must not return stale cached admin User after demotion in long-lived workers.'
        );
        $this->assertNull(
            $resolve->invoke($saver, $params),
            'EmailAddress\Saver must reject deactivated non-system users so checkChangeIsForbidden fails closed.'
        );
    }

    public function testPhoneSaverDoesNotCacheStaleAdminOrAcceptInactiveActor(): void
    {
        $adminUser = $this->createMock(User::class);
        $adminUser->method('isSystem')->willReturn(false);
        $adminUser->method('isActive')->willReturn(true);

        $demotedUser = $this->createMock(User::class);
        $demotedUser->method('isSystem')->willReturn(false);
        $demotedUser->method('isActive')->willReturn(true);

        $deactivatedUser = $this->createMock(User::class);
        $deactivatedUser->method('isSystem')->willReturn(false);
        $deactivatedUser->method('isActive')->willReturn(false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->exactly(3))
            ->method('getById')
            ->with('u-worker-2')
            ->willReturnOnConsecutiveCalls($adminUser, $demotedUser, $deactivatedUser);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('hasUser')->willReturn(true);
        $appState->method('getUserId')->willReturn('system');

        $saver = new PhoneSaver(
            $em,
            $appState,
            $this->createMock(PhoneAccessChecker::class),
            $this->createMock(Metadata::class),
            $this->createMock(PhoneLoader::class),
        );

        $resolve = new ReflectionMethod($saver, 'resolveUser');
        $params = Params::create()->withRawOptions([SaveOption::MODIFIED_BY_ID => 'u-worker-2']);

        $this->assertSame($adminUser, $resolve->invoke($saver, $params));
        $this->assertSame(
            $demotedUser,
            $resolve->invoke($saver, $params),
            'PhoneNumber\Saver must not return stale cached admin User after demotion in long-lived workers.'
        );
        $this->assertNull(
            $resolve->invoke($saver, $params),
            'PhoneNumber\Saver must reject deactivated non-system users so checkChangeIsForbidden fails closed.'
        );
    }
}
