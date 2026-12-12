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
use Espo\Entities\EmailAddress;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Entity;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\RDBRepository;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Repositories\PhoneNumber as PhoneNumberRepository;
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

        $accessChecker = $this->createMock(EmailAccessChecker::class);
        $accessChecker->expects($this->never())->method('checkEdit');

        $saver = new EmailSaver(
            $em,
            $appState,
            $accessChecker,
            $this->createMock(EmailLoader::class),
        );

        $entity = $this->createMock(Entity::class);
        $entity->method('isNew')->willReturn(false);

        $resolve = new ReflectionMethod($saver, 'resolveActorUser');
        $checkForbidden = new ReflectionMethod($saver, 'checkChangeIsForbidden');
        $params = Params::create()->withRawOptions([SaveOption::MODIFIED_BY_ID => 'u-worker-1']);

        $this->assertSame($adminUser, $resolve->invoke($saver, $entity, $params));
        $this->assertSame(
            $demotedUser,
            $resolve->invoke($saver, $entity, $params),
            'EmailAddress\Saver must not return stale cached admin User after demotion in long-lived workers.'
        );
        $this->assertTrue(
            $checkForbidden->invoke($saver, $this->createMock(EmailAddress::class), $entity, $params),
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

        $accessChecker = $this->createMock(PhoneAccessChecker::class);
        $accessChecker->expects($this->never())->method('checkEdit');

        $saver = new PhoneSaver(
            $em,
            $appState,
            $accessChecker,
            $this->createMock(Metadata::class),
            $this->createMock(PhoneLoader::class),
        );

        $entity = $this->createMock(Entity::class);
        $entity->method('isNew')->willReturn(false);

        $resolve = new ReflectionMethod($saver, 'resolveActorUser');
        $checkForbidden = new ReflectionMethod($saver, 'checkChangeIsForbidden');
        $params = Params::create()->withRawOptions([SaveOption::MODIFIED_BY_ID => 'u-worker-2']);

        $this->assertSame($adminUser, $resolve->invoke($saver, $entity, $params));
        $this->assertSame(
            $demotedUser,
            $resolve->invoke($saver, $entity, $params),
            'PhoneNumber\Saver must not return stale cached admin User after demotion in long-lived workers.'
        );
        $this->assertTrue(
            $checkForbidden->invoke($saver, $this->createMock(PhoneNumber::class), $entity, $params),
            'PhoneNumber\Saver must reject deactivated non-system users so checkChangeIsForbidden fails closed.'
        );
    }

    public function testEmailSaverStoreDataChecksActorAccessAcrossMultipleAddresses(): void
    {
        $actor = $this->createMock(User::class);
        $actor->method('isSystem')->willReturn(false);
        $actor->method('isActive')->willReturn(true);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->exactly(2))
            ->method('getById')
            ->with('u-batch-email')
            ->willReturn($actor);

        $email1 = $this->createMock(EmailAddress::class);
        $email1->method('getId')->willReturn('ea-1');
        $email1->method('isOptedOut')->willReturn(false);
        $email1->method('isInvalid')->willReturn(false);

        $email2 = $this->createMock(EmailAddress::class);
        $email2->method('getId')->willReturn('ea-2');
        $email2->method('isOptedOut')->willReturn(false);
        $email2->method('isInvalid')->willReturn(false);

        $emailRepo = $this->createMock(EmailAddressRepository::class);
        $emailRepo->method('getEmailAddressData')->willReturn([
            (object) ['emailAddress' => 'a@example.com', 'lower' => 'a@example.com', 'primary' => true, 'optOut' => false, 'invalid' => false],
            (object) ['emailAddress' => 'b@example.com', 'lower' => 'b@example.com', 'primary' => false, 'optOut' => false, 'invalid' => false],
        ]);
        $emailRepo->method('getByAddress')->willReturnCallback(
            static fn (string $addr): ?EmailAddress => match (strtolower($addr)) {
                'a@example.com' => $email1,
                'b@example.com' => $email2,
                default => null,
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->method('getRepository')->with(EmailAddress::ENTITY_TYPE)->willReturn($emailRepo);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
        $em->expects($this->never())->method('saveEntity');

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('hasUser')->willReturn(true);
        $appState->method('getUserId')->willReturn('system');

        $accessChecker = $this->createMock(EmailAccessChecker::class);
        $accessChecker->expects($this->exactly(2))->method('checkEdit')->with($actor)->willReturn(false);

        $saver = new EmailSaver($em, $appState, $accessChecker, $this->createMock(EmailLoader::class));

        $entity = $this->createMock(Entity::class);
        $entity->method('isNew')->willReturn(false);
        $entity->method('getId')->willReturn('c-1');
        $entity->method('getEntityType')->willReturn('Contact');
        $entity->method('has')->willReturnCallback(
            static fn (string $attr): bool => $attr === 'emailAddressData'
        );
        $entity->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                'emailAddress' => 'a@example.com',
                'emailAddressData' => [
                    (object) ['emailAddress' => 'a@example.com', 'primary' => true, 'optOut' => true, 'invalid' => false],
                    (object) ['emailAddress' => 'b@example.com', 'primary' => false, 'optOut' => true, 'invalid' => false],
                ],
                default => null,
            }
        );

        $storeData = new ReflectionMethod($saver, 'storeData');
        $storeData->invoke($saver, $entity, Params::create()->withRawOptions([SaveOption::MODIFIED_BY_ID => 'u-batch-email']));
    }

    public function testPhoneSaverStoreDataChecksActorAccessAcrossMultipleNumbers(): void
    {
        $actor = $this->createMock(User::class);
        $actor->method('isSystem')->willReturn(false);
        $actor->method('isActive')->willReturn(true);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->exactly(2))
            ->method('getById')
            ->with('u-batch-phone')
            ->willReturn($actor);

        $phone1 = $this->createMock(PhoneNumber::class);
        $phone1->method('getId')->willReturn('pn-1');
        $phone1->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'type' ? 'Mobile' : false);

        $phone2 = $this->createMock(PhoneNumber::class);
        $phone2->method('getId')->willReturn('pn-2');
        $phone2->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'type' ? 'Office' : false);

        $phoneRepo = $this->createMock(PhoneNumberRepository::class);
        $phoneRepo->method('getPhoneNumberData')->willReturn([
            (object) ['phoneNumber' => '+1111111111', 'type' => 'Mobile', 'primary' => true, 'optOut' => false, 'invalid' => false],
            (object) ['phoneNumber' => '+2222222222', 'type' => 'Office', 'primary' => false, 'optOut' => false, 'invalid' => false],
        ]);
        $phoneRepo->method('getByNumber')->willReturnCallback(
            static fn (string $num): ?PhoneNumber => match ($num) {
                '+1111111111' => $phone1,
                '+2222222222' => $phone2,
                default => null,
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->method('getRepository')->with(PhoneNumber::ENTITY_TYPE)->willReturn($phoneRepo);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
        $em->expects($this->never())->method('saveEntity');

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('hasUser')->willReturn(true);
        $appState->method('getUserId')->willReturn('system');

        $accessChecker = $this->createMock(PhoneAccessChecker::class);
        $accessChecker->expects($this->exactly(2))->method('checkEdit')->with($actor)->willReturn(false);

        $saver = new PhoneSaver(
            $em,
            $appState,
            $accessChecker,
            $this->createMock(Metadata::class),
            $this->createMock(PhoneLoader::class),
        );

        $entity = $this->createMock(Entity::class);
        $entity->method('isNew')->willReturn(false);
        $entity->method('getId')->willReturn('c-2');
        $entity->method('getEntityType')->willReturn('Contact');
        $entity->method('has')->willReturnCallback(
            static fn (string $attr): bool => $attr === 'phoneNumberData'
        );
        $entity->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                'phoneNumber' => '+1111111111',
                'phoneNumberData' => [
                    (object) ['phoneNumber' => '+1111111111', 'type' => 'Mobile', 'primary' => true, 'optOut' => true, 'invalid' => false],
                    (object) ['phoneNumber' => '+2222222222', 'type' => 'Office', 'primary' => false, 'optOut' => true, 'invalid' => false],
                ],
                default => null,
            }
        );

        $storeData = new ReflectionMethod($saver, 'storeData');
        $storeData->invoke($saver, $entity, Params::create()->withRawOptions([SaveOption::MODIFIED_BY_ID => 'u-batch-phone']));
    }
}
