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

use Espo\Core\Formula\Exceptions\NotAllowedUsage;
use Espo\Core\Formula\Manager as FormulaManager;
use Espo\Entities\EmailAddress;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;

class ClearAttributeHardeningTest extends \tests\integration\Core\BaseTestCase
{
    public function testClearAttributeEnforcesSystemRestrictionPreAndPostClearWithRollback(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getInjectableFactory()->create(FormulaManager::class);

        $superAdmin = $this->createUser([
            'userName' => 'clearattr_super_admin',
            'type' => User::TYPE_SUPER_ADMIN,
            'emailAddress' => 'clearattr-sa@example.test',
            'phoneNumber' => '+1-555-883-1122',
        ], []);
        $superAdmin = $em->getEntityById(User::ENTITY_TYPE, $superAdmin->getId());
        $this->assertNotNull($superAdmin);

        // 1. Pathway A: Meeting.users (usersIds=null -> usersColumns=<superAdmin> -> entity\clearAttribute('usersIds')).
        $meeting = $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'ClearAttr Meeting',
            'dateStart' => '2026-12-01 10:00:00',
            'dateEnd' => '2026-12-01 11:00:00',
        ]);
        $meetingReloaded = $em->getEntityById(Meeting::ENTITY_TYPE, $meeting->getId());
        $this->assertNotNull($meetingReloaded);

        $clearUsersBlocked = false;
        try {
            $fm->run(
                "usersIds = null; usersColumns = object\\set(object\\create(), '{$superAdmin->getId()}', object\\set(object\\create(), 'status', 'Declined')); entity\\clearAttribute('usersIds');",
                $meetingReloaded
            );
        } catch (NotAllowedUsage) {
            $clearUsersBlocked = true;
        }
        $this->assertTrue(
            $clearUsersBlocked,
            'QA 03:24 HIGH-2: entity\\clearAttribute("usersIds") exposing super-admin usersColumns must throw NotAllowedUsage.'
        );
        // Verify rollback preserved usersIds = null so saving afterward leaves super-admin unrelated in DB.
        $this->assertTrue($meetingReloaded->has('usersIds'));
        $this->assertNull($meetingReloaded->get('usersIds'));
        $em->saveEntity($meetingReloaded);
        $this->assertFalse(
            $em->getRDBRepository(Meeting::ENTITY_TYPE)->getRelation($meetingReloaded, 'users')->isRelated($superAdmin),
            'QA 03:24 HIGH-2: Rollback after rejected clearAttribute("usersIds") must leave super-admin unrelated.'
        );

        // 2. Pathway B (EmailAddress & PhoneNumber):
        //    set *Data = [benign] -> set primary = <sa> & optOut = true -> entity\clearAttribute('*Data').
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'ClearAttr',
            'lastName' => 'EmailPhone',
        ]);
        $contactReloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contact->getId());
        $this->assertNotNull($contactReloaded);

        $clearEmailDataBlocked = false;
        try {
            $fm->run(
                "emailAddressData = list(object\\set(object\\create(), 'emailAddress', 'benign-clearattr@example.test')); emailAddress = 'clearattr-sa@example.test'; emailAddressIsOptedOut = true; entity\\clearAttribute('emailAddressData');",
                $contactReloaded
            );
        } catch (NotAllowedUsage) {
            $clearEmailDataBlocked = true;
        }
        $this->assertTrue($clearEmailDataBlocked);
        $this->assertTrue($contactReloaded->has('emailAddressData'));
        $this->assertIsArray($contactReloaded->get('emailAddressData'));

        $clearPhoneDataBlocked = false;
        try {
            $fm->run(
                "phoneNumberData = list(object\\set(object\\create(), 'phoneNumber', '+1-555-883-0000')); phoneNumber = '+1-555-883-1122'; phoneNumberIsOptedOut = true; entity\\clearAttribute('phoneNumberData');",
                $contactReloaded
            );
        } catch (NotAllowedUsage) {
            $clearPhoneDataBlocked = true;
        }
        $this->assertTrue($clearPhoneDataBlocked);
        $this->assertTrue($contactReloaded->has('phoneNumberData'));
        $this->assertIsArray($contactReloaded->get('phoneNumberData'));

        $em->saveEntity($contactReloaded);
        $saEmail = $em->getRDBRepositoryByClass(EmailAddress::class)->where(['lower' => 'clearattr-sa@example.test'])->findOne();
        $saPhone = $em->getRDBRepositoryByClass(PhoneNumber::class)->where(['name' => '+1-555-883-1122'])->findOne();
        $this->assertNotNull($saEmail);
        $this->assertNotNull($saPhone);
        $this->assertFalse($saEmail->isOptedOut());
        $this->assertFalse($saPhone->isOptedOut());

        // 3. Pre-clear assertUpdate() must remain enforced:
        //    (a) entity\clearAttribute('type') on a NEW super-admin User must throw NotAllowedUsage and preserve type.
        $newSuperAdmin = $em->getNewEntity(User::ENTITY_TYPE);
        $newSuperAdmin->set([
            'userName' => 'clearattr_new_sa',
            'type' => User::TYPE_SUPER_ADMIN,
        ]);
        $clearNewSaTypeBlocked = false;
        try {
            $fm->run("entity\\clearAttribute('type');", $newSuperAdmin);
        } catch (NotAllowedUsage) {
            $clearNewSaTypeBlocked = true;
        }
        $this->assertTrue(
            $clearNewSaTypeBlocked,
            'QA 03:24 HIGH-2: entity\\clearAttribute("type") on a new super-admin User must throw NotAllowedUsage.'
        );
        $this->assertSame(User::TYPE_SUPER_ADMIN, $newSuperAdmin->get('type'));

        //    (b) entity\clearAttribute('emailAddress') on a Contact with pending super-admin emailAddress must throw NotAllowedUsage.
        $pendingContact = $em->getNewEntity(Contact::ENTITY_TYPE);
        $pendingContact->set(['lastName' => 'PendingSa', 'emailAddress' => 'clearattr-sa@example.test']);
        $stripPendingBlocked = false;
        try {
            $fm->run("entity\\clearAttribute('emailAddress');", $pendingContact);
        } catch (NotAllowedUsage) {
            $stripPendingBlocked = true;
        }
        $this->assertTrue(
            $stripPendingBlocked,
            'QA 03:24 HIGH-2: entity\\clearAttribute("emailAddress") must not strip a pending super-admin write.'
        );
        $this->assertSame('clearattr-sa@example.test', $pendingContact->get('emailAddress'));

        // 4. Positive control: clearing a normal non-restricted attribute on a Contact still works.
        $contactOk = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'ClearOk',
            'lastName' => 'Normal',
            'description' => 'Temp',
        ]);
        $contactOkReloaded = $em->getEntityById(Contact::ENTITY_TYPE, $contactOk->getId());
        $this->assertNotNull($contactOkReloaded);
        $fm->run("entity\\clearAttribute('description');", $contactOkReloaded);
        $this->assertFalse($contactOkReloaded->has('description'));
    }
}
