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

namespace tests\integration\Espo\Core\Security;

use Espo\Core\FieldProcessing\EmailAddress\AccessChecker as EmailAddressAccessChecker;
use Espo\Core\FieldProcessing\PhoneNumber\AccessChecker as PhoneNumberAccessChecker;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\EmailAddress;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Contact;

class EmailPhoneAccessCheckerHardeningTest extends \tests\integration\Core\BaseTestCase
{
    public function testAccessCheckerEnforcesInactiveDeletedAndUnboundedSuperAdminChecks(): void
    {
        $em = $this->getEntityManager();
        $emailAccessChecker = $this->getInjectableFactory()->create(EmailAddressAccessChecker::class);
        $phoneAccessChecker = $this->getInjectableFactory()->create(PhoneNumberAccessChecker::class);

        $regularAdmin = $this->createUser([
            'userName' => 'epac_reg_admin',
            'type' => User::TYPE_ADMIN,
        ], []);
        $regularAdmin = $em->getEntityById(User::ENTITY_TYPE, $regularAdmin->getId());
        $this->assertNotNull($regularAdmin);

        $fullSuperAdmin = $this->createUser([
            'userName' => 'epac_full_super_admin',
            'type' => User::TYPE_SUPER_ADMIN,
        ], []);
        $fullSuperAdmin = $em->getEntityById(User::ENTITY_TYPE, $fullSuperAdmin->getId());
        $this->assertNotNull($fullSuperAdmin);

        // 1. Inactive super-admin must NOT be skipped by EmailAddress\AccessChecker or PhoneNumber\AccessChecker.
        $inactiveSuperAdmin = $this->createUser([
            'userName' => 'epac_inactive_sa',
            'type' => User::TYPE_SUPER_ADMIN,
            'isActive' => false,
            'emailAddress' => 'epac-inactive-sa@example.test',
            'phoneNumber' => '+1-555-881-3344',
        ], []);
        $inactiveSuperAdmin = $em->getEntityById(User::ENTITY_TYPE, $inactiveSuperAdmin->getId());
        $this->assertNotNull($inactiveSuperAdmin);

        $inactiveSaEmail = $em->getRDBRepositoryByClass(EmailAddress::class)
            ->where(['lower' => 'epac-inactive-sa@example.test'])
            ->findOne();
        $inactiveSaPhone = $em->getRDBRepositoryByClass(PhoneNumber::class)
            ->where(['name' => '+1-555-881-3344'])
            ->findOne();
        $this->assertNotNull($inactiveSaEmail);
        $this->assertNotNull($inactiveSaPhone);

        $inactiveSharedContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'InactiveSa',
            'lastName' => 'Shared',
            'emailAddress' => 'epac-inactive-sa@example.test',
            'phoneNumber' => '+1-555-881-3344',
        ]);

        $this->assertFalse(
            $emailAccessChecker->checkEdit($regularAdmin, $inactiveSaEmail, $inactiveSharedContact),
            'QA 20:58 HIGH-4: EmailAddress\\AccessChecker must NOT skip inactive super-admin User.'
        );
        $this->assertFalse(
            $phoneAccessChecker->checkEdit($regularAdmin, $inactiveSaPhone, $inactiveSharedContact),
            'QA 20:58 HIGH-4: PhoneNumber\\AccessChecker must NOT skip inactive super-admin User.'
        );
        $this->assertTrue($emailAccessChecker->isLinkedToProtectedUser($inactiveSaEmail));
        $this->assertTrue($phoneAccessChecker->isLinkedToProtectedUser($inactiveSaPhone));
        $this->assertTrue($emailAccessChecker->isLinkedToProtectedUser($inactiveSaEmail, $inactiveSharedContact));
        $this->assertFalse($emailAccessChecker->isLinkedToProtectedUser($inactiveSaEmail, $inactiveSuperAdmin));
        $this->assertFalse($phoneAccessChecker->isLinkedToProtectedUser($inactiveSaPhone, $inactiveSuperAdmin));

        // 2. Soft-deleted super-admin (->withDeleted()) must STILL block regular admin & return true from isLinkedToProtectedUser().
        $deletedSuperAdmin = $this->createUser([
            'userName' => 'epac_deleted_sa',
            'type' => User::TYPE_SUPER_ADMIN,
            'emailAddress' => 'epac-deleted-sa@example.test',
            'phoneNumber' => '+1-555-881-4455',
        ], []);
        $deletedSaEmail = $em->getRDBRepositoryByClass(EmailAddress::class)
            ->where(['lower' => 'epac-deleted-sa@example.test'])
            ->findOne();
        $deletedSaPhone = $em->getRDBRepositoryByClass(PhoneNumber::class)
            ->where(['name' => '+1-555-881-4455'])
            ->findOne();
        $this->assertNotNull($deletedSaEmail);
        $this->assertNotNull($deletedSaPhone);

        $deletedSharedContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'DeletedSa',
            'lastName' => 'Shared',
            'emailAddress' => 'epac-deleted-sa@example.test',
            'phoneNumber' => '+1-555-881-4455',
        ]);
        $em->removeEntity($deletedSuperAdmin);

        $this->assertFalse(
            $emailAccessChecker->checkEdit($regularAdmin, $deletedSaEmail, $deletedSharedContact),
            'QA 20:58 HIGH-4: Soft-deleted super-admin must still block regular admin in EmailAddress\\AccessChecker.'
        );
        $this->assertFalse(
            $phoneAccessChecker->checkEdit($regularAdmin, $deletedSaPhone, $deletedSharedContact),
            'QA 20:58 HIGH-4: Soft-deleted super-admin must still block regular admin in PhoneNumber\\AccessChecker.'
        );
        $this->assertTrue($emailAccessChecker->isLinkedToProtectedUser($deletedSaEmail));
        $this->assertTrue($phoneAccessChecker->isLinkedToProtectedUser($deletedSaPhone));

        // 3. R1 BLOCKER-1: Unbounded User check past LOOKUP_MAX_SIZE = 50:
        //    Link 55 Contacts FIRST (rows #1..#55 in entity_email_address / entity_phone_number),
        //    then link super-admin LAST (row #56, strictly beyond limit(0, 50)).
        $saEmail = $em->createEntity(EmailAddress::ENTITY_TYPE, [
            'name' => 'epac-row56-sa@example.test',
        ]);
        $saPhone = $em->createEntity(PhoneNumber::ENTITY_TYPE, [
            'name' => '+1-555-881-5656',
            'type' => 'Mobile',
        ]);

        $firstCrowdContact = null;
        for ($i = 0; $i < 55; $i++) {
            $c = $em->createEntity(Contact::ENTITY_TYPE, [
                'firstName' => 'Crowd' . $i,
                'lastName' => 'Epac',
            ]);
            $em->getRDBRepository(Contact::ENTITY_TYPE)
                ->getRelation($c, 'emailAddresses')
                ->relate($saEmail, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);
            $em->getRDBRepository(Contact::ENTITY_TYPE)
                ->getRelation($c, 'phoneNumbers')
                ->relate($saPhone, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);
            $firstCrowdContact ??= $c;
        }
        $this->assertNotNull($firstCrowdContact);

        // Relate super-admin as row #56 (strictly after the 55 Contacts).
        $row56SuperAdmin = $this->createUser([
            'userName' => 'epac_row56_sa',
            'type' => User::TYPE_SUPER_ADMIN,
        ], []);
        $row56SuperAdmin = $em->getEntityById(User::ENTITY_TYPE, $row56SuperAdmin->getId());
        $this->assertNotNull($row56SuperAdmin);
        $em->getRDBRepository(User::ENTITY_TYPE)
            ->getRelation($row56SuperAdmin, 'emailAddresses')
            ->relate($saEmail, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);
        $em->getRDBRepository(User::ENTITY_TYPE)
            ->getRelation($row56SuperAdmin, 'phoneNumbers')
            ->relate($saPhone, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);

        $this->assertFalse(
            $emailAccessChecker->checkEdit($regularAdmin, $saEmail, $firstCrowdContact),
            'QA 20:58 HIGH-4: Super-admin linked as row #56 (> LOOKUP_MAX_SIZE=50) must still block regular admin.'
        );
        $this->assertFalse(
            $phoneAccessChecker->checkEdit($regularAdmin, $saPhone, $firstCrowdContact),
            'QA 20:58 HIGH-4: Super-admin linked as row #56 (> LOOKUP_MAX_SIZE=50) must still block regular admin.'
        );

        // Caller privilege matrix on super-admin-linked address/phone:
        // Full unscoped super-admin is allowed; OAuth2-scoped super-admin without User/Admin scope is denied.
        $this->assertTrue($emailAccessChecker->checkEdit($fullSuperAdmin, $saEmail, $firstCrowdContact));
        $this->assertTrue($phoneAccessChecker->checkEdit($fullSuperAdmin, $saPhone, $firstCrowdContact));

        $scopedSuperAdmin = $em->getEntityById(User::ENTITY_TYPE, $fullSuperAdmin->getId());
        $this->assertNotNull($scopedSuperAdmin);
        $scopedSuperAdmin->setScopes([Contact::ENTITY_TYPE]);
        $this->assertFalse($emailAccessChecker->checkEdit($scopedSuperAdmin, $saEmail, $firstCrowdContact));
        $this->assertFalse($phoneAccessChecker->checkEdit($scopedSuperAdmin, $saPhone, $firstCrowdContact));

        // Unlinking super-admin (join row deleted = 1) must NOT lock out regular admin or trip isLinkedToProtectedUser().
        $em->getRDBRepository(User::ENTITY_TYPE)
            ->getRelation($row56SuperAdmin, 'emailAddresses')
            ->unrelate($saEmail, [SaveOption::SKIP_HOOKS => true]);
        $em->getRDBRepository(User::ENTITY_TYPE)
            ->getRelation($row56SuperAdmin, 'phoneNumbers')
            ->unrelate($saPhone, [SaveOption::SKIP_HOOKS => true]);

        $this->assertFalse($emailAccessChecker->isLinkedToProtectedUser($saEmail));
        $this->assertFalse($phoneAccessChecker->isLinkedToProtectedUser($saPhone));
        $this->assertTrue($emailAccessChecker->checkEdit($regularAdmin, $saEmail, $firstCrowdContact));
        $this->assertTrue($phoneAccessChecker->checkEdit($regularAdmin, $saPhone, $firstCrowdContact));

        // 4. R1 BLOCKER-2: System User linked to email/phone denies both regular admin and super-admin.
        $systemUser = $em->getRDBRepositoryByClass(User::class)
            ->where(['userName' => SystemUser::NAME])
            ->findOne();
        $this->assertNotNull($systemUser);

        $sysEmail = $em->createEntity(EmailAddress::ENTITY_TYPE, ['name' => 'epac-sys@example.test']);
        $sysPhone = $em->createEntity(PhoneNumber::ENTITY_TYPE, ['name' => '+1-555-881-0001', 'type' => 'Mobile']);
        $sysContact = $em->createEntity(Contact::ENTITY_TYPE, ['firstName' => 'Sys', 'lastName' => 'Shared']);
        $em->getRDBRepository(User::ENTITY_TYPE)
            ->getRelation($systemUser, 'emailAddresses')
            ->relate($sysEmail, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);
        $em->getRDBRepository(User::ENTITY_TYPE)
            ->getRelation($systemUser, 'phoneNumbers')
            ->relate($sysPhone, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);
        $em->getRDBRepository(Contact::ENTITY_TYPE)
            ->getRelation($sysContact, 'emailAddresses')
            ->relate($sysEmail, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);
        $em->getRDBRepository(Contact::ENTITY_TYPE)
            ->getRelation($sysContact, 'phoneNumbers')
            ->relate($sysPhone, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);

        $this->assertTrue($emailAccessChecker->isLinkedToProtectedUser($sysEmail));
        $this->assertTrue($phoneAccessChecker->isLinkedToProtectedUser($sysPhone));
        $this->assertFalse($emailAccessChecker->checkEdit($regularAdmin, $sysEmail, $sysContact));
        $this->assertFalse($phoneAccessChecker->checkEdit($regularAdmin, $sysPhone, $sysContact));
        $this->assertFalse($emailAccessChecker->checkEdit($fullSuperAdmin, $sysEmail, $sysContact));
        $this->assertFalse($phoneAccessChecker->checkEdit($fullSuperAdmin, $sysPhone, $sysContact));

        // 5. R1 BLOCKER-2: Rewritten non-User sth() loop & >50 non-User truncation check (NO User linked):
        //    55 own-editable Contacts linked FIRST, 1 uneditable other-owner Contact linked 56th.
        $ownOnlyUser = $this->createUser([
            'userName' => 'epac_own_only_user',
            'type' => User::TYPE_REGULAR,
        ], [
            'data' => [
                Contact::ENTITY_TYPE => ['read' => 'all', 'edit' => 'own'],
            ],
        ]);
        $ownOnlyUser = $em->getEntityById(User::ENTITY_TYPE, $ownOnlyUser->getId());
        $this->assertNotNull($ownOnlyUser);

        $nonUserEmail = $em->createEntity(EmailAddress::ENTITY_TYPE, ['name' => 'epac-nonuser-56@example.test']);
        $nonUserPhone = $em->createEntity(PhoneNumber::ENTITY_TYPE, ['name' => '+1-555-881-7756', 'type' => 'Mobile']);

        $firstOwnContact = null;
        for ($i = 0; $i < 55; $i++) {
            $ownC = $em->createEntity(Contact::ENTITY_TYPE, [
                'firstName' => 'Own' . $i,
                'lastName' => 'Epac',
                'assignedUserId' => $ownOnlyUser->getId(),
            ]);
            $em->getRDBRepository(Contact::ENTITY_TYPE)
                ->getRelation($ownC, 'emailAddresses')
                ->relate($nonUserEmail, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);
            $em->getRDBRepository(Contact::ENTITY_TYPE)
                ->getRelation($ownC, 'phoneNumbers')
                ->relate($nonUserPhone, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);
            $firstOwnContact ??= $ownC;
        }
        $this->assertNotNull($firstOwnContact);

        // Positive control (non-User sth() loop traverses all 54 other editable Contacts -> true).
        $this->assertTrue($emailAccessChecker->checkEdit($ownOnlyUser, $nonUserEmail, $firstOwnContact));
        $this->assertTrue($phoneAccessChecker->checkEdit($ownOnlyUser, $nonUserPhone, $firstOwnContact));

        // Now relate an uneditable Contact owned by $regularAdmin as row #56 -> must return false.
        $otherOwnerContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'OtherOwner',
            'lastName' => 'Row56',
            'assignedUserId' => $regularAdmin->getId(),
        ]);
        $em->getRDBRepository(Contact::ENTITY_TYPE)
            ->getRelation($otherOwnerContact, 'emailAddresses')
            ->relate($nonUserEmail, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);
        $em->getRDBRepository(Contact::ENTITY_TYPE)
            ->getRelation($otherOwnerContact, 'phoneNumbers')
            ->relate($nonUserPhone, ['primary' => true], [SaveOption::SKIP_HOOKS => true]);

        $this->assertFalse(
            $emailAccessChecker->checkEdit($ownOnlyUser, $nonUserEmail, $firstOwnContact),
            'QA 20:58 HIGH-4: Uneditable non-User Contact at row #56 (>50) must deny edit in EmailAddress\\AccessChecker.'
        );
        $this->assertFalse(
            $phoneAccessChecker->checkEdit($ownOnlyUser, $nonUserPhone, $firstOwnContact),
            'QA 20:58 HIGH-4: Uneditable non-User Contact at row #56 (>50) must deny edit in PhoneNumber\\AccessChecker.'
        );

        // 6. Portal-user own-contact exception (positive control for both EmailAddress & PhoneNumber,
        //    and denial when linked to a different Contact's portal user).
        $portalContactA = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'PortalA',
            'lastName' => 'Contact',
            'assignedUserId' => $ownOnlyUser->getId(),
            'emailAddress' => 'epac-portal-a@example.test',
            'phoneNumber' => '+1-555-881-6001',
        ]);
        $portalContactB = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'PortalB',
            'lastName' => 'Contact',
            'assignedUserId' => $ownOnlyUser->getId(),
            'emailAddress' => 'epac-portal-a@example.test',
            'phoneNumber' => '+1-555-881-6001',
        ]);
        $this->createUser([
            'userName' => 'epac_portal_user_a',
            'type' => User::TYPE_PORTAL,
            'contactId' => $portalContactA->getId(),
            'emailAddress' => 'epac-portal-a@example.test',
            'phoneNumber' => '+1-555-881-6001',
        ], []);

        $portalEmail = $em->getRDBRepositoryByClass(EmailAddress::class)
            ->where(['lower' => 'epac-portal-a@example.test'])
            ->findOne();
        $portalPhone = $em->getRDBRepositoryByClass(PhoneNumber::class)
            ->where(['name' => '+1-555-881-6001'])
            ->findOne();
        $this->assertNotNull($portalEmail);
        $this->assertNotNull($portalPhone);

        // Editing Contact A (the portal user's own contact) is allowed; editing Contact B (different contact) is denied.
        $this->assertTrue($emailAccessChecker->checkEdit($ownOnlyUser, $portalEmail, $portalContactA));
        $this->assertTrue($phoneAccessChecker->checkEdit($ownOnlyUser, $portalPhone, $portalContactA));
        $this->assertFalse($emailAccessChecker->checkEdit($ownOnlyUser, $portalEmail, $portalContactB));
        $this->assertFalse($phoneAccessChecker->checkEdit($ownOnlyUser, $portalPhone, $portalContactB));

        // 7. AUDIT-F2: Soft-deleted & inactive NON-protected (regular) users must NOT poison shared
        //    EmailAddress/PhoneNumber records for non-admin edits or GDPR erasure (restoring BC),
        //    while an active regular user MUST still deny non-admin edits.
        $inactiveRegularUser = $this->createUser([
            'userName' => 'epac_inactive_reg',
            'type' => User::TYPE_REGULAR,
            'isActive' => false,
            'emailAddress' => 'epac-inactive-reg@example.test',
            'phoneNumber' => '+1-555-881-7001',
        ], []);
        $inactiveRegContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'InactiveReg',
            'lastName' => 'Shared',
            'assignedUserId' => $ownOnlyUser->getId(),
            'emailAddress' => 'epac-inactive-reg@example.test',
            'phoneNumber' => '+1-555-881-7001',
        ]);
        $inactiveRegEmail = $em->getRDBRepositoryByClass(EmailAddress::class)
            ->where(['lower' => 'epac-inactive-reg@example.test'])
            ->findOne();
        $inactiveRegPhone = $em->getRDBRepositoryByClass(PhoneNumber::class)
            ->where(['name' => '+1-555-881-7001'])
            ->findOne();
        $this->assertNotNull($inactiveRegEmail);
        $this->assertNotNull($inactiveRegPhone);

        $this->assertTrue(
            $emailAccessChecker->checkEdit($ownOnlyUser, $inactiveRegEmail, $inactiveRegContact),
            'AUDIT-F2: Inactive non-protected regular user must not poison shared EmailAddress for non-admin edits.'
        );
        $this->assertTrue(
            $phoneAccessChecker->checkEdit($ownOnlyUser, $inactiveRegPhone, $inactiveRegContact),
            'AUDIT-F2: Inactive non-protected regular user must not poison shared PhoneNumber for non-admin edits.'
        );

        $deletedRegularUser = $this->createUser([
            'userName' => 'epac_deleted_reg',
            'type' => User::TYPE_REGULAR,
            'isActive' => true,
            'emailAddress' => 'epac-deleted-reg@example.test',
            'phoneNumber' => '+1-555-881-7002',
        ], []);
        $deletedRegContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'DeletedReg',
            'lastName' => 'Shared',
            'assignedUserId' => $ownOnlyUser->getId(),
            'emailAddress' => 'epac-deleted-reg@example.test',
            'phoneNumber' => '+1-555-881-7002',
        ]);
        $em->removeEntity($deletedRegularUser);

        $deletedRegEmail = $em->getRDBRepositoryByClass(EmailAddress::class)
            ->where(['lower' => 'epac-deleted-reg@example.test'])
            ->findOne();
        $deletedRegPhone = $em->getRDBRepositoryByClass(PhoneNumber::class)
            ->where(['name' => '+1-555-881-7002'])
            ->findOne();
        $this->assertNotNull($deletedRegEmail);
        $this->assertNotNull($deletedRegPhone);

        $this->assertTrue(
            $emailAccessChecker->checkEdit($ownOnlyUser, $deletedRegEmail, $deletedRegContact),
            'AUDIT-F2: Soft-deleted non-protected regular user must not permanently poison shared EmailAddress.'
        );
        $this->assertTrue(
            $phoneAccessChecker->checkEdit($ownOnlyUser, $deletedRegPhone, $deletedRegContact),
            'AUDIT-F2: Soft-deleted non-protected regular user must not permanently poison shared PhoneNumber.'
        );

        // Negative control: an active regular user MUST still block non-admin edits.
        $this->createUser([
            'userName' => 'epac_active_reg',
            'type' => User::TYPE_REGULAR,
            'isActive' => true,
            'emailAddress' => 'epac-active-reg@example.test',
            'phoneNumber' => '+1-555-881-7003',
        ], []);
        $activeRegContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'ActiveReg',
            'lastName' => 'Shared',
            'assignedUserId' => $ownOnlyUser->getId(),
            'emailAddress' => 'epac-active-reg@example.test',
            'phoneNumber' => '+1-555-881-7003',
        ]);
        $activeRegEmail = $em->getRDBRepositoryByClass(EmailAddress::class)
            ->where(['lower' => 'epac-active-reg@example.test'])
            ->findOne();
        $activeRegPhone = $em->getRDBRepositoryByClass(PhoneNumber::class)
            ->where(['name' => '+1-555-881-7003'])
            ->findOne();
        $this->assertNotNull($activeRegEmail);
        $this->assertNotNull($activeRegPhone);
        $this->assertFalse($emailAccessChecker->checkEdit($ownOnlyUser, $activeRegEmail, $activeRegContact));
        $this->assertFalse($phoneAccessChecker->checkEdit($ownOnlyUser, $activeRegPhone, $activeRegContact));

        // 8. AUDIT-F3: Unscoped system user must be allowed to edit EmailAddress/PhoneNumber linked to
        //    super-admin or system users (e.g., DataPrivacy\Erasor under system user), while scoped system
        //    user without User/Admin scope must remain denied.
        $this->assertTrue(
            $emailAccessChecker->checkEdit($systemUser, $inactiveSaEmail, $inactiveSharedContact),
            'AUDIT-F3: Unscoped system user must be allowed on super-admin-linked EmailAddress.'
        );
        $this->assertTrue(
            $phoneAccessChecker->checkEdit($systemUser, $inactiveSaPhone, $inactiveSharedContact),
            'AUDIT-F3: Unscoped system user must be allowed on super-admin-linked PhoneNumber.'
        );
        $this->assertTrue(
            $emailAccessChecker->checkEdit($systemUser, $sysEmail, $sysContact),
            'AUDIT-F3: Unscoped system user must be allowed on system-linked EmailAddress.'
        );
        $this->assertTrue(
            $phoneAccessChecker->checkEdit($systemUser, $sysPhone, $sysContact),
            'AUDIT-F3: Unscoped system user must be allowed on system-linked PhoneNumber.'
        );
        $this->assertTrue($emailAccessChecker->checkEdit($systemUser, $activeRegEmail, $activeRegContact));
        $this->assertTrue($phoneAccessChecker->checkEdit($systemUser, $activeRegPhone, $activeRegContact));

        $scopedSystemUser = $em->getEntityById(User::ENTITY_TYPE, $systemUser->getId());
        $this->assertNotNull($scopedSystemUser);
        $scopedSystemUser->setScopes([Contact::ENTITY_TYPE]);
        $this->assertFalse($emailAccessChecker->checkEdit($scopedSystemUser, $inactiveSaEmail, $inactiveSharedContact));
        $this->assertFalse($phoneAccessChecker->checkEdit($scopedSystemUser, $inactiveSaPhone, $inactiveSharedContact));
        $this->assertFalse($emailAccessChecker->checkEdit($scopedSystemUser, $sysEmail, $sysContact));
        $this->assertFalse($phoneAccessChecker->checkEdit($scopedSystemUser, $sysPhone, $sysContact));
    }
}
