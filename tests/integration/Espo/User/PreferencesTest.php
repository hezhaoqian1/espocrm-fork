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

namespace tests\integration\Espo\User;

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Utils\Json;
use Espo\Entities\Autofollow;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\ORM\Name\Attribute;
use Espo\Tools\App\PreferencesService;
use tests\integration\Core\BaseTestCase;

class PreferencesTest extends BaseTestCase
{
    public function testRegularAndPortalUsersCannotOverwriteAnotherUsersPreferencesViaBodyId(): void
    {
        $em = $this->getEntityManager();

        $victimAdmin = $this->createUser([
            'userName' => 'pref_victim_admin',
            'type' => User::TYPE_ADMIN,
        ], []);

        $victimPrefs = $em->getEntityById(Preferences::ENTITY_TYPE, $victimAdmin->getId());
        $this->assertInstanceOf(Preferences::class, $victimPrefs);
        $victimPrefs->set([
            'timeZone' => 'America/New_York',
            'language' => 'en_US',
            'autoFollowEntityTypeList' => [Account::ENTITY_TYPE],
        ]);
        $em->saveEntity($victimPrefs);

        $regularUser = $this->createUser([
            'userName' => 'pref_attacker_reg',
            'type' => User::TYPE_REGULAR,
        ], []);

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Pref Security Portal',
            'isActive' => true,
        ]);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'PrefPortalContact',
        ]);
        $portalUser = $this->createUser([
            'userName' => 'pref_attacker_portal',
            'portalsIds' => [$portal->getId()],
            'contactId' => $contact->getId(),
        ], [], true);

        // 1. Authenticate genuinely as the regular user and verify active session user.
        $this->authenticate('pref_attacker_reg', password: '1');
        $this->assertSame(
            $regularUser->getId(),
            $this->getContainer()->getByClass(User::class)->getId(),
            'Test must actually execute as the regular user (not system).'
        );

        $service = $this->getInjectableFactory()->create(PreferencesService::class);

        // Regular user must be denied direct cross-user operations on victim admin.
        foreach (['read', 'update', 'resetToDefaults', 'resetDashboard'] as $op) {
            $denied = false;
            try {
                match ($op) {
                    'read' => $service->read($victimAdmin->getId()),
                    'update' => $service->update($victimAdmin->getId(), (object) ['timeZone' => 'UTC']),
                    'resetToDefaults' => $service->resetToDefaults($victimAdmin->getId()),
                    'resetDashboard' => $service->resetDashboard($victimAdmin->getId()),
                };
            } catch (Forbidden) {
                $denied = true;
            }
            $this->assertTrue($denied, "Regular user must be denied direct {$op} on another user's preferences.");
        }

        // Regular user attempts PUT /Preferences/{ownId} with body {"id": victimAdminId}.
        $regularBlocked = false;
        try {
            $service->update($regularUser->getId(), (object) [
                'id' => $victimAdmin->getId(),
                'timeZone' => 'Asia/Tokyo',
                'autoFollowEntityTypeList' => [],
            ]);
        } catch (Forbidden) {
            $regularBlocked = true;
        }
        $this->assertTrue($regularBlocked, 'Regular user must not overwrite another user preferences via body id.');

        // Non-string body id (null / int / array) must also be rejected.
        foreach ([null, 1, ['1']] as $badId) {
            $blocked = false;
            try {
                $service->update($regularUser->getId(), (object) [
                    'id' => $badId,
                    'timeZone' => 'UTC',
                ]);
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue($blocked, 'Non-string body id must be rejected with Forbidden.');
        }

        // Legitimate self-update WITH matching own id must succeed.
        $ownUpdated = $service->update($regularUser->getId(), (object) [
            'id' => $regularUser->getId(),
            'timeZone' => 'Europe/London',
        ]);
        $this->assertSame($regularUser->getId(), $ownUpdated->getId());
        $this->assertSame('Europe/London', $ownUpdated->get('timeZone'));
        $this->assertFalse($ownUpdated->get('isPortalUser'));

        // Legitimate self-update WITHOUT id in payload must also succeed.
        $ownPatchUpdated = $service->update($regularUser->getId(), (object) [
            'timeZone' => 'Europe/Paris',
        ]);
        $this->assertSame($regularUser->getId(), $ownPatchUpdated->getId());
        $this->assertSame('Europe/Paris', $ownPatchUpdated->get('timeZone'));

        // 2. Authenticate genuinely as the portal user.
        $this->auth(
            userName: 'pref_attacker_portal',
            portalId: $portal->getId(),
        );
        $portalApp = $this->createApplication(
            portalId: $portal->getId(),
            reuse: true,
        );
        $this->setApplication($portalApp);
        $this->assertSame(
            $portalUser->getId(),
            $this->getContainer()->getByClass(User::class)->getId(),
            'Test must actually execute as the portal user.'
        );

        $portalService = $this->getInjectableFactory()->create(PreferencesService::class);

        $portalBlocked = false;
        try {
            $portalService->update($portalUser->getId(), (object) [
                'id' => $victimAdmin->getId(),
                'timeZone' => 'Pacific/Auckland',
            ]);
        } catch (Forbidden) {
            $portalBlocked = true;
        }
        $this->assertTrue($portalBlocked, 'Portal user must not overwrite admin preferences via body id.');

        // Portal user legitimate own update must succeed and strip ACTION_READ forbidden attributes.
        $portalUpdated = $portalService->update($portalUser->getId(), (object) [
            'id' => $portalUser->getId(),
            'timeZone' => 'Europe/Berlin',
            'autoFollowEntityTypeList' => [Account::ENTITY_TYPE],
        ]);
        $this->assertSame($portalUser->getId(), $portalUpdated->getId());
        $this->assertSame('Europe/Berlin', $portalUpdated->get('timeZone'));
        $this->assertTrue($portalUpdated->get('isPortalUser'));
        $this->assertFalse(
            $portalUpdated->has('autoFollowEntityTypeList'),
            'Portal Preferences update response must clear ACTION_READ forbidden attributes.'
        );
        $this->assertFalse(
            $portalUpdated->has('dashboardLayout'),
            'Portal Preferences update response must clear dashboardLayout.'
        );

        // 3. Leave portal app and verify raw MariaDB preferences & autofollow rows directly (bypassing repo cache).
        $this->authenticate(null);
        $em = $this->getEntityManager();

        $select = $em->getQueryBuilder()
            ->select()
            ->from(Preferences::ENTITY_TYPE)
            ->select([Attribute::ID, 'data'])
            ->where([Attribute::ID => $victimAdmin->getId()])
            ->limit(0, 1)
            ->build();
        $row = $em->getQueryExecutor()->execute($select)->fetch();
        $this->assertIsArray($row);

        $decoded = Json::decode($row['data']);
        $this->assertSame('America/New_York', $decoded->timeZone ?? null);
        $this->assertSame('en_US', $decoded->language ?? null);
        $this->assertFalse(
            property_exists($decoded, Attribute::ID),
            'Preferences JSON data column must not persist an id property.'
        );

        $autofollowCount = $em->getRDBRepository(Autofollow::ENTITY_TYPE)
            ->where([
                'userId' => $victimAdmin->getId(),
                'entityType' => Account::ENTITY_TYPE,
            ])
            ->count();
        $this->assertSame(1, $autofollowCount, 'Victim admin autofollow rows must not be wiped.');

        // Also verify Repositories\Preferences::loadData() safely ignores a corrupted non-string id in raw JSON.
        $corruptedJson = Json::encode(['id' => ['corrupted'], 'timeZone' => 'America/Chicago']);
        $updateCorrupt = $em->getQueryBuilder()
            ->update()
            ->in(Preferences::ENTITY_TYPE)
            ->set(['data' => $corruptedJson])
            ->where([Attribute::ID => $regularUser->getId()])
            ->build();
        $em->getQueryExecutor()->execute($updateCorrupt);

        // Fresh application guarantees an empty in-memory Repositories\Preferences::$data cache.
        $this->reCreateApplication();
        $freshEm = $this->getEntityManager();
        $loadedCorrupt = $freshEm->getEntityById(Preferences::ENTITY_TYPE, $regularUser->getId());
        $this->assertInstanceOf(Preferences::class, $loadedCorrupt);
        $this->assertSame($regularUser->getId(), $loadedCorrupt->getId());
        $this->assertSame('America/Chicago', $loadedCorrupt->get('timeZone'));

        // Verify storeAutoFollowEntityTypeList safely ignores non-array/non-string items without throwing.
        $loadedCorrupt->set('autoFollowEntityTypeList', [Account::ENTITY_TYPE, 123, ['bad']]);
        $freshEm->saveEntity($loadedCorrupt);
        $regAutofollowCount = $freshEm->getRDBRepository(Autofollow::ENTITY_TYPE)
            ->where([
                'userId' => $regularUser->getId(),
                'entityType' => Account::ENTITY_TYPE,
            ])
            ->count();
        $this->assertSame(1, $regAutofollowCount);

        $loadedCorrupt->set('autoFollowEntityTypeList', 'not-an-array');
        $freshEm->saveEntity($loadedCorrupt);
        $regAutofollowAfterNonArray = $freshEm->getRDBRepository(Autofollow::ENTITY_TYPE)
            ->where([
                'userId' => $regularUser->getId(),
            ])
            ->count();
        $this->assertSame(0, $regAutofollowAfterNonArray);
    }

    public function testAdminTargetUserRestrictionsSuperAdminSelfAccessAndNonExistentReset(): void
    {
        $regularAdmin = $this->createUser([
            'userName' => 'pref_reg_admin',
            'type' => User::TYPE_ADMIN,
        ], []);

        $superAdmin = $this->createUser([
            'userName' => 'pref_super_admin',
            'type' => User::TYPE_SUPER_ADMIN,
        ], []);

        $regularUser = $this->createUser([
            'userName' => 'pref_normal_target',
            'type' => User::TYPE_REGULAR,
        ], []);

        // Authenticate genuinely as the regular admin (not system).
        $this->authenticate('pref_reg_admin', password: '1');
        $this->assertSame(
            $regularAdmin->getId(),
            $this->getContainer()->getByClass(User::class)->getId(),
            'Test must actually execute as the regular admin user.'
        );
        $service = $this->getInjectableFactory()->create(PreferencesService::class);

        // Regular admin must NOT read, update, resetToDefaults, or resetDashboard for super-admin or system user.
        foreach ([$superAdmin->getId(), 'system'] as $protectedId) {
            foreach (['read', 'update', 'resetToDefaults', 'resetDashboard'] as $op) {
                $blocked = false;
                try {
                    match ($op) {
                        'read' => $service->read($protectedId),
                        'update' => $service->update($protectedId, (object) ['timeZone' => 'UTC']),
                        'resetToDefaults' => $service->resetToDefaults($protectedId),
                        'resetDashboard' => $service->resetDashboard($protectedId),
                    };
                } catch (Forbidden) {
                    $blocked = true;
                }
                $this->assertTrue($blocked, "Regular admin must be forbidden from {$op} on {$protectedId} preferences.");
            }
        }

        // Resetting a nonexistent user must throw NotFound.
        $notFound = false;
        try {
            $service->resetToDefaults('nonexistent_pref_user_id');
        } catch (NotFound) {
            $notFound = true;
        }
        $this->assertTrue($notFound, 'resetToDefaults on nonexistent user must throw NotFound.');

        // Regular admin CAN legitimately update and reset a normal user's preferences.
        $updated = $service->update($regularUser->getId(), (object) ['timeZone' => 'Asia/Singapore']);
        $this->assertSame('Asia/Singapore', $updated->get('timeZone'));

        $service->resetToDefaults($regularUser->getId());
        $afterReset = $service->read($regularUser->getId());
        $this->assertNotSame('Asia/Singapore', $afterReset->get('timeZone'));

        // Authenticate genuinely as super-admin and verify positive self-access (read/update/resetToDefaults).
        $this->authenticate('pref_super_admin', password: '1');
        $this->assertSame(
            $superAdmin->getId(),
            $this->getContainer()->getByClass(User::class)->getId(),
            'Test must actually execute as the super-admin user.'
        );
        $superService = $this->getInjectableFactory()->create(PreferencesService::class);

        $superUpdated = $superService->update($superAdmin->getId(), (object) ['timeZone' => 'Asia/Seoul']);
        $this->assertSame('Asia/Seoul', $superUpdated->get('timeZone'));
        $superRead = $superService->read($superAdmin->getId());
        $this->assertSame('Asia/Seoul', $superRead->get('timeZone'));
        $superService->resetToDefaults($superAdmin->getId());
        $superAfterReset = $superService->read($superAdmin->getId());
        $this->assertNotSame('Asia/Seoul', $superAfterReset->get('timeZone'));
    }
}
