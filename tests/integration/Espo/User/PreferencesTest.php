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

use Espo\Controllers\Preferences as PreferencesController;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Binding\BindingContainerBuilder;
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

    public function testF8PreferencesResetPreservesEditForbiddenFieldsReadCheckAndCorruptJsonHandling(): void
    {
        $em = $this->getEntityManager();

        // 1. Repository save hygiene (no 'name' persisted) & autofollow deduplication.
        $regularUser = $this->createUser([
            'userName' => 'pref_f8_regular',
            'type' => User::TYPE_REGULAR,
        ], []);

        $regPrefs = $em->getEntityById(Preferences::ENTITY_TYPE, $regularUser->getId());
        $regPrefs->set([
            'timeZone' => 'Europe/Berlin',
            'name' => 'DerivedNameShouldNotPersist',
            'autoFollowEntityTypeList' => [Account::ENTITY_TYPE, Account::ENTITY_TYPE],
        ]);
        $em->saveEntity($regPrefs);

        $afCount = $em->getRDBRepository(Autofollow::ENTITY_TYPE)
            ->where(['userId' => $regularUser->getId(), 'entityType' => Account::ENTITY_TYPE])
            ->count();
        $this->assertSame(
            1,
            $afCount,
            'F8: storeAutoFollowEntityTypeList() must deduplicate entityType entries.'
        );

        $rawRow = $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->select()
                ->from(Preferences::ENTITY_TYPE)
                ->select(['data'])
                ->where([Attribute::ID => $regularUser->getId()])
                ->build()
        )->fetch();
        $decodedRaw = Json::decode($rawRow['data']);
        $this->assertFalse(
            property_exists($decodedRaw, 'name'),
            'F8: Repositories\\Preferences::save() must not persist non-storable attribute "name".'
        );

        // 2. Real portal user (aclPortal.json forbids editing signature/dashboardLayout/dashletsOptions):
        //    resetToDefaults() MUST preserve ACTION_EDIT-forbidden fields while resetting editable timeZone.
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            'name' => 'Pref F8 Portal',
            'isActive' => true,
        ]);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'PrefF8PortalContact',
        ]);
        $portalUser = $this->createUser([
            'userName' => 'pref_f8_portal',
            'portalsIds' => [$portal->getId()],
            'contactId' => $contact->getId(),
        ], [], true);

        $customLayout = [(object) ['name' => 'AdminLockedDashboard', 'layout' => []]];
        $customDashlets = (object) ['d1' => (object) ['title' => 'Pinned']];

        $portalPrefs = $em->getEntityById(Preferences::ENTITY_TYPE, $portalUser->getId());
        $portalPrefs->set([
            'timeZone' => 'Asia/Tokyo',
            'signature' => 'PortalAdminPinnedSignature',
            'dashboardLayout' => $customLayout,
            'dashletsOptions' => $customDashlets,
        ]);
        $em->saveEntity($portalPrefs);

        $this->auth(
            userName: 'pref_f8_portal',
            portalId: $portal->getId(),
        );
        $portalApp = $this->createApplication(
            portalId: $portal->getId(),
            reuse: true,
        );
        $this->setApplication($portalApp);

        $portalService = $this->getInjectableFactory()->create(PreferencesService::class);
        $portalService->resetToDefaults($portalUser->getId());

        // Inspect persisted DB values as system user (portal user cannot read forbidden fields).
        $this->authenticate(null);
        $reloadedPortalPrefs = $this->getEntityManager()->getEntityById(Preferences::ENTITY_TYPE, $portalUser->getId());
        $this->assertSame(
            'PortalAdminPinnedSignature',
            $reloadedPortalPrefs->get('signature'),
            'F8: resetToDefaults() must preserve ACTION_EDIT-forbidden signature.'
        );
        $this->assertSame(
            'AdminLockedDashboard',
            $reloadedPortalPrefs->get('dashboardLayout')[0]->name ?? null,
            'F8: resetToDefaults() must preserve ACTION_EDIT-forbidden dashboardLayout.'
        );
        $this->assertSame(
            'Pinned',
            $reloadedPortalPrefs->get('dashletsOptions')->d1->title ?? null,
            'F8: resetToDefaults() must preserve ACTION_EDIT-forbidden dashletsOptions.'
        );
        $this->assertNotSame(
            'Asia/Tokyo',
            $reloadedPortalPrefs->get('timeZone'),
            'F8: Editable timeZone must still be reset to default.'
        );

        // 3. Regular user with dashletsOptions edit-forbidden in ACL must be blocked from resetDashboard().
        $this->authenticate('pref_f8_regular', password: '1');
        $dashletsLockedAcl = $this->createMock(Acl::class);
        $dashletsLockedAcl->method('checkAdmin')->willReturn(false);
        $dashletsLockedAcl->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $dashletsLockedAcl->method('getScopeForbiddenAttributeList')->willReturn(['dashletsOptions']);

        $dashletsLockedService = $this->getInjectableFactory()->createWithBinding(
            PreferencesService::class,
            BindingContainerBuilder::create()->bindInstance(Acl::class, $dashletsLockedAcl)->build()
        );
        $resetDashBlocked = false;
        try {
            $dashletsLockedService->resetDashboard($regularUser->getId());
        } catch (Forbidden) {
            $resetDashBlocked = true;
        }
        $this->assertTrue(
            $resetDashBlocked,
            'F8: resetDashboard() must check dashletsOptions in ACTION_EDIT forbidden list.'
        );

        // 4. DELETE /Preferences/{ownId} when Preferences.read=no & edit=own must NOT wipe DB before read() fails.
        $noReadAcl = $this->createMock(Acl::class);
        $noReadAcl->method('checkAdmin')->willReturn(false);
        $noReadAcl->method('getLevel')->willReturnCallback(
            static fn (string $scope, string $action): string =>
                $action === Table::ACTION_READ ? Table::LEVEL_NO : Table::LEVEL_OWN
        );
        $noReadAcl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $noReadService = $this->getInjectableFactory()->createWithBinding(
            PreferencesService::class,
            BindingContainerBuilder::create()->bindInstance(Acl::class, $noReadAcl)->build()
        );
        $prefController = $this->getInjectableFactory()->createWithBinding(
            PreferencesController::class,
            BindingContainerBuilder::create()->bindInstance(PreferencesService::class, $noReadService)->build()
        );

        $deleteBlocked = false;
        try {
            $prefController->deleteActionDelete(
                $this->createRequest('DELETE', routeParams: ['id' => $regularUser->getId()])
            );
        } catch (Forbidden) {
            $deleteBlocked = true;
        }
        $this->assertTrue($deleteBlocked, 'F8: DELETE /Preferences/:id with read=no must throw Forbidden.');

        $this->authenticate(null);
        $reloadedReg = $this->getEntityManager()->getEntityById(Preferences::ENTITY_TYPE, $regularUser->getId());
        $this->assertSame(
            'Europe/Berlin',
            $reloadedReg->get('timeZone'),
            'F8: DELETE /Preferences/:id must NOT mutate DB before checking read() access.'
        );

        // 5. Corrupt JSON, SQL NULL, and non-object JSON in preferences.data must fall back cleanly
        //    to defaults (using reCreateApplication() so Repositories\Preferences::$data cache is truly cleared).
        foreach (['{corrupt-json', null, '[1,2]'] as $badJson) {
            $em = $this->getEntityManager();
            $em->getQueryExecutor()->execute(
                $em->getQueryBuilder()
                    ->update()
                    ->in(Preferences::ENTITY_TYPE)
                    ->set(['data' => $badJson])
                    ->where([Attribute::ID => $regularUser->getId()])
                    ->build()
            );

            $this->reCreateApplication();
            $recoveredPrefs = $this->getEntityManager()->getEntityById(Preferences::ENTITY_TYPE, $regularUser->getId());
            $this->assertInstanceOf(Preferences::class, $recoveredPrefs);
            $this->assertSame($regularUser->getId(), $recoveredPrefs->getId());
            $this->assertNotSame(
                'Europe/Berlin',
                $recoveredPrefs->get('timeZone'),
                'F8: Corrupt/NULL/non-object JSON in preferences.data must genuinely reload from DB and fall back to defaults.'
            );
        }
    }

    public function testResetToDefaultsStaleCacheAndRollbackCacheConsistency(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser([
            'userName' => 'pref_b1e_user',
            'password' => '1',
            'type' => User::TYPE_REGULAR,
        ], []);

        $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $this->assertInstanceOf(Preferences::class, $prefs);
        $prefs->set([
            'timeZone' => 'America/Chicago',
            'dashboardLayout' => [(object) ['name' => 'InitialTab', 'layout' => []]],
        ]);
        $em->saveEntity($prefs);

        // 1. Stale in-memory cache + concurrent admin DB update to ACTION_EDIT-forbidden dashboardLayout:
        //    PreferencesService::resetToDefaults() MUST lock and reload from DB inside the transaction
        //    so concurrent admin changes to edit=no fields are NOT silently wiped.
        $this->authenticate('pref_b1e_user', password: '1');
        $userEm = $this->getEntityManager();
        // Prime Repositories\Preferences::$data[$userId] (just as Controllers\Preferences::deleteActionDelete() calls read()).
        $primed = $userEm->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $this->assertInstanceOf(Preferences::class, $primed);

        // Simulate concurrent admin commit updating dashboardLayout directly in DB after cache was primed.
        $concurrentData = Json::encode([
            'timeZone' => 'America/Chicago',
            'dashboardLayout' => [(object) ['name' => 'AdminConcurrentTab', 'layout' => []]],
        ]);
        $userEm->getQueryExecutor()->execute(
            $userEm->getQueryBuilder()
                ->update()
                ->in(Preferences::ENTITY_TYPE)
                ->set(['data' => $concurrentData])
                ->where([Attribute::ID => $user->getId()])
                ->build()
        );

        $lockedDashAcl = $this->createMock(Acl::class);
        $lockedDashAcl->method('checkAdmin')->willReturn(false);
        $lockedDashAcl->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $lockedDashAcl->method('getScopeForbiddenAttributeList')->willReturn(['dashboardLayout']);

        $lockedService = $this->getInjectableFactory()->createWithBinding(
            PreferencesService::class,
            BindingContainerBuilder::create()->bindInstance(Acl::class, $lockedDashAcl)->build()
        );
        $lockedService->resetToDefaults($user->getId());

        $this->reCreateApplication();
        $afterReset = $this->getEntityManager()->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $this->assertSame(
            'AdminConcurrentTab',
            $afterReset->get('dashboardLayout')[0]->name ?? null,
            'B1e-F1: resetToDefaults() must reload locked DB row inside tx and preserve concurrent admin edit=no updates.'
        );
        $this->assertNotSame(
            'America/Chicago',
            $afterReset->get('timeZone'),
            'B1e-F1: Editable timeZone must still be reset to default.'
        );

        // 2. Rollback cache-DB consistency: rolled-back saveEntity() and resetToDefaults() MUST NOT poison
        //    Repositories\Preferences::$data in memory.
        $em = $this->getEntityManager();
        $prefsCommitted = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $prefsCommitted->set('timeZone', 'America/Chicago');
        $em->saveEntity($prefsCommitted);

        try {
            $em->getTransactionManager()->run(static function () use ($em, $user): void {
                $p = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
                $p->set('timeZone', 'Pacific/Auckland');
                $em->saveEntity($p);

                throw new \RuntimeException('Abort outer tx after Preferences save');
            });
        } catch (\RuntimeException) {}

        $afterSaveRollback = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $this->assertSame(
            'America/Chicago',
            $afterSaveRollback->get('timeZone'),
            'B1e-F1: Rolled-back Preferences::save() must invalidate in-memory repository cache.'
        );

        try {
            $em->getTransactionManager()->run(static function () use ($em, $user): void {
                /** @var \Espo\Repositories\Preferences $repo */
                $repo = $em->getRepository(Preferences::ENTITY_TYPE);
                $repo->resetToDefaults($user->getId());

                throw new \RuntimeException('Abort outer tx after Preferences resetToDefaults');
            });
        } catch (\RuntimeException) {}

        $afterResetRollback = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $this->assertSame(
            'America/Chicago',
            $afterResetRollback->get('timeZone'),
            'B1e-F1: Rolled-back Preferences::resetToDefaults() must invalidate in-memory repository cache.'
        );
    }

    public function testUpdateAndDashboardDeployReloadLockedRowWithoutStaleCacheOverwrite(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'userName' => 'pref_b1f_admin',
            'password' => '1',
            'type' => User::TYPE_ADMIN,
        ], []);

        $user = $this->createUser([
            'userName' => 'pref_b1f_user',
            'password' => '1',
            'type' => User::TYPE_REGULAR,
        ], []);

        $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $prefs->set([
            'timeZone' => 'UTC',
            'dateFormat' => 'MM/DD/YYYY',
        ]);
        $em->saveEntity($prefs);

        // 1. Prime cache, then simulate concurrent DB commit updating timeZone -> 'Asia/Tokyo',
        //    then call PreferencesService::update(['dateFormat' => 'YYYY-MM-DD']).
        $this->authenticate('pref_b1f_user', password: '1');
        $userEm = $this->getEntityManager();
        $userEm->getEntityById(Preferences::ENTITY_TYPE, $user->getId()); // prime stale cache

        $userEm->getQueryExecutor()->execute(
            $userEm->getQueryBuilder()
                ->update()
                ->in(Preferences::ENTITY_TYPE)
                ->set(['data' => Json::encode(['timeZone' => 'Asia/Tokyo', 'dateFormat' => 'MM/DD/YYYY'])])
                ->where([Attribute::ID => $user->getId()])
                ->build()
        );

        $prefService = $this->getInjectableFactory()->create(PreferencesService::class);
        $prefService->update($user->getId(), (object) ['dateFormat' => 'YYYY-MM-DD']);

        $this->reCreateApplication();
        $afterUpdate = $this->getEntityManager()->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $this->assertSame(
            'Asia/Tokyo',
            $afterUpdate->get('timeZone'),
            'B1f-F3: PreferencesService::update() must reload locked DB row so concurrent timeZone update is not erased.'
        );
        $this->assertSame('YYYY-MM-DD', $afterUpdate->get('dateFormat'));

        // 2. Dashboard\Service::deployTemplateToUsers() must also clear stale cache and lock before applying template.
        $em = $this->getEntityManager();
        $tpl = $em->createEntity(\Espo\Entities\DashboardTemplate::ENTITY_TYPE, [
            'name' => 'B1f Concurrent Deploy Template',
            'layout' => [(object) ['name' => 'DeployedTab', 'layout' => []]],
            'dashletsOptions' => (object) [],
        ]);

        $this->authenticate('pref_b1f_admin', password: '1');
        $adminEm = $this->getEntityManager();
        $adminEm->getEntityById(Preferences::ENTITY_TYPE, $user->getId()); // prime stale cache with Asia/Tokyo

        $adminEm->getQueryExecutor()->execute(
            $adminEm->getQueryBuilder()
                ->update()
                ->in(Preferences::ENTITY_TYPE)
                ->set(['data' => Json::encode(['timeZone' => 'Europe/Paris', 'dateFormat' => 'YYYY-MM-DD'])])
                ->where([Attribute::ID => $user->getId()])
                ->build()
        );

        $this->getInjectableFactory()
            ->create(\Espo\Tools\Dashboard\Service::class)
            ->deployTemplateToUsers($tpl->getId(), [$user->getId()]);

        $this->reCreateApplication();
        $afterDeploy = $this->getEntityManager()->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $this->assertSame(
            'Europe/Paris',
            $afterDeploy->get('timeZone'),
            'B1f-F3: Dashboard\\Service::deployTemplateToUsers() must preserve concurrent Preferences edits.'
        );
        $this->assertSame('DeployedTab', $afterDeploy->get('dashboardLayout')[0]->name ?? null);
    }

    public function testPreferencesSaveAtomicallyRollsBackDataAndCacheWhenAutofollowFails(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser([
            'userName' => 'pref_b1g_atomic_user',
            'type' => User::TYPE_REGULAR,
        ], []);

        $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $prefs->set([
            'timeZone' => 'UTC',
            'autoFollowEntityTypeList' => [Account::ENTITY_TYPE],
        ]);
        $em->saveEntity($prefs);

        $failingRepo = new class (
            $em,
            $em->getEntityFactory()
        ) extends \Espo\Repositories\Preferences {
            protected function storeAutoFollowEntityTypeList(\Espo\ORM\Entity $entity): void
            {
                $delete = $this->entityManager
                    ->getQueryBuilder()
                    ->delete()
                    ->from(Autofollow::ENTITY_TYPE)
                    ->where(['userId' => $entity->getId()])
                    ->build();
                $this->entityManager->getQueryExecutor()->execute($delete);

                throw new \RuntimeException('Simulated autofollow write failure');
            }
        };
        $failingRepo->setMetadata($this->getContainer()->getByClass(\Espo\Core\Utils\Metadata::class));
        $failingRepo->setConfig($this->getContainer()->getByClass(\Espo\Core\Utils\Config::class));

        $entityToSave = $failingRepo->getById($user->getId());
        $this->assertInstanceOf(Preferences::class, $entityToSave);
        $entityToSave->set([
            'timeZone' => 'Asia/Tokyo',
            'autoFollowEntityTypeList' => [Account::ENTITY_TYPE, 'Case'],
        ]);

        $threw = false;
        try {
            $failingRepo->save($entityToSave);
        } catch (\RuntimeException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Expected simulated autofollow write failure.');

        // In-memory cache on the same repository instance must NOT be poisoned with uncommitted Asia/Tokyo.
        $cachedAfterFail = $failingRepo->getById($user->getId());
        $this->assertSame(
            'UTC',
            $cachedAfterFail->get('timeZone'),
            'B1g: Failed Preferences::save() must roll back in-memory cache.'
        );

        // Persisted DB rows in both preferences and autofollow must be rolled back atomically.
        $this->reCreateApplication();
        $freshEm = $this->getEntityManager();
        $dbAfterFail = $freshEm->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $this->assertSame(
            'UTC',
            $dbAfterFail->get('timeZone'),
            'B1g: Failed Preferences::save() must roll back preferences table upsert.'
        );
        $autofollowCount = $freshEm->getRDBRepository(Autofollow::ENTITY_TYPE)
            ->where([
                'userId' => $user->getId(),
                'entityType' => Account::ENTITY_TYPE,
            ])
            ->count();
        $this->assertSame(
            1,
            $autofollowCount,
            'B1g: Failed Preferences::save() must roll back autofollow deletion.'
        );
    }

    public function testB1jPreferencesServiceEnforcesScopedOAuthTokenAcl(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser([
            'userName' => 'pref_b1j_scoped_user',
            'type' => User::TYPE_REGULAR,
            'password' => '1',
        ], []);

        $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $prefs->set('signature', 'B1jOriginalSignature');
        $em->saveEntity($prefs);

        $aclManager = $this->getContainer()->getByClass(\Espo\Core\AclManager::class);

        // 1. Token scoped ONLY to ['Account'] MUST be denied read/update/resetToDefaults/resetDashboard.
        $scopedUser = $em->getEntityById(User::ENTITY_TYPE, $user->getId());
        $scopedUser->setScopes([Account::ENTITY_TYPE]);
        $scopedAcl = $aclManager->createUserAcl($scopedUser);

        $scopedService = $this->getInjectableFactory()->createWithBinding(
            PreferencesService::class,
            BindingContainerBuilder::create()
                ->bindInstance(User::class, $scopedUser)
                ->bindInstance(Acl::class, $scopedAcl)
                ->build()
        );

        foreach ([
            'read' => static fn () => $scopedService->read($user->getId()),
            'update' => static fn () => $scopedService->update($user->getId(), (object) ['signature' => 'B1jHijacked']),
            'resetToDefaults' => static fn () => $scopedService->resetToDefaults($user->getId()),
            'resetDashboard' => static fn () => $scopedService->resetDashboard($user->getId()),
        ] as $op => $fn) {
            $blocked = false;
            try {
                $fn();
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "B1j/AF-04: PreferencesService::{$op}() must throw Forbidden for ['Account']-scoped OAuth2 token."
            );
        }

        $reloaded = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $this->assertSame('B1jOriginalSignature', $reloaded->get('signature'));

        // 2. Positive controls: Scope::GLOBAL, ['Preferences'], and unscoped users remain allowed.
        foreach ([
            [\Espo\Core\Acl\Scope::GLOBAL],
            [Preferences::ENTITY_TYPE],
            null,
        ] as $allowedScopes) {
            $okUser = $em->getEntityById(User::ENTITY_TYPE, $user->getId());
            if ($allowedScopes !== null) {
                $okUser->setScopes($allowedScopes);
            }
            $okAcl = $aclManager->createUserAcl($okUser);
            $okService = $this->getInjectableFactory()->createWithBinding(
                PreferencesService::class,
                BindingContainerBuilder::create()
                    ->bindInstance(User::class, $okUser)
                    ->bindInstance(Acl::class, $okAcl)
                    ->build()
            );

            $readRes = $okService->read($user->getId());
            $this->assertSame('B1jOriginalSignature', $readRes->get('signature'));
        }
    }
}
