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

namespace tests\integration\Espo\Modules\Crm;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\NotFound;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Tools\Lead\Convert\Params;
use Espo\Modules\Crm\Tools\Lead\Convert\Values;
use Espo\Modules\Crm\Tools\Lead\ConvertService;
use tests\integration\Core\BaseTestCase;

class LeadConvertAtomicityTest extends BaseTestCase
{
    public function testDownstreamOpportunityFailureRollsBackAccountAndContact(): void
    {
        $em = $this->getEntityManager();

        $lead = $em->createEntity(Lead::ENTITY_TYPE, [
            'firstName' => 'Rollback',
            'lastName' => 'Lead',
            'status' => Lead::STATUS_IN_PROCESS,
        ]);

        /** @var ConvertService $service */
        $service = $this->getInjectableFactory()->create(ConvertService::class);

        $uniqueAccountName = 'AtomicRollbackAcc-' . $lead->getId();
        $uniqueContactLast = 'AtomicRollbackCon-' . $lead->getId();

        $records = Values::create()
            ->with(Account::ENTITY_TYPE, (object) ['name' => $uniqueAccountName])
            ->with(Contact::ENTITY_TYPE, (object) [
                'firstName' => 'Alice',
                'lastName' => $uniqueContactLast,
            ])
            // Missing required amount & closeDate triggers BadRequest inside processOpportunity()
            // AFTER Account and Contact have been inserted.
            ->with(Opportunity::ENTITY_TYPE, (object) [
                'name' => 'InvalidOpp-' . $lead->getId(),
            ]);

        $caught = false;

        try {
            $service->convert($lead->getId(), $records, new Params(skipDuplicateCheck: true));
        } catch (BadRequest) {
            $caught = true;
        }

        $this->assertTrue($caught, 'Invalid Opportunity payload must throw BadRequest.');

        $orphanedAccount = $em->getRDBRepositoryByClass(Account::class)
            ->where(['name' => $uniqueAccountName])
            ->findOne();
        $this->assertNull($orphanedAccount, 'Account created before Opportunity failure must be rolled back.');

        $orphanedContact = $em->getRDBRepositoryByClass(Contact::class)
            ->where(['lastName' => $uniqueContactLast])
            ->findOne();
        $this->assertNull($orphanedContact, 'Contact created before Opportunity failure must be rolled back.');

        $reloadedLead = $em->getRDBRepositoryByClass(Lead::class)->getById($lead->getId());
        $this->assertNotNull($reloadedLead);
        $this->assertSame(Lead::STATUS_IN_PROCESS, $reloadedLead->getStatus());
        $this->assertNull($reloadedLead->get('createdAccountId'));
        $this->assertNull($reloadedLead->get('createdContactId'));
        $this->assertNull($reloadedLead->get('createdOpportunityId'));
    }

    public function testAtomicSuccessAndRejectSecondConvertAndSoftDeletedLead(): void
    {
        $em = $this->getEntityManager();

        $lead = $em->createEntity(Lead::ENTITY_TYPE, [
            'firstName' => 'Valid',
            'lastName' => 'Prospect',
            'status' => Lead::STATUS_IN_PROCESS,
        ]);

        /** @var ConvertService $service */
        $service = $this->getInjectableFactory()->create(ConvertService::class);

        $records = Values::create()
            ->with(Account::ENTITY_TYPE, (object) ['name' => 'AtomicAcc-' . $lead->getId()])
            ->with(Contact::ENTITY_TYPE, (object) ['firstName' => 'Valid', 'lastName' => 'Prospect'])
            ->with(Opportunity::ENTITY_TYPE, (object) [
                'name' => 'AtomicOpp-' . $lead->getId(),
                'amount' => 1000,
                'closeDate' => '2027-01-15',
            ]);

        $converted = $service->convert($lead->getId(), $records, new Params(skipDuplicateCheck: true));

        $this->assertSame(Lead::STATUS_CONVERTED, $converted->getStatus());

        $origAccountId = $converted->get('createdAccountId');
        $origContactId = $converted->get('createdContactId');
        $origOppId = $converted->get('createdOpportunityId');

        $this->assertNotEmpty($origAccountId);
        $this->assertNotEmpty($origContactId);
        $this->assertNotEmpty($origOppId);

        // Second conversion attempt on already-converted Lead must fail with 409 Conflict
        // without creating duplicates or clobbering original links.
        $secondRecords = Values::create()
            ->with(Account::ENTITY_TYPE, (object) ['name' => 'DuplicateSecondAcc-' . $lead->getId()]);

        $caughtConflict = false;

        try {
            $service->convert($lead->getId(), $secondRecords, new Params(skipDuplicateCheck: true));
        } catch (Conflict) {
            $caughtConflict = true;
        }

        $this->assertTrue($caughtConflict, 'Re-converting an already Converted Lead must throw Conflict.');
        $this->assertNull(
            $em->getRDBRepositoryByClass(Account::class)
                ->where(['name' => 'DuplicateSecondAcc-' . $lead->getId()])
                ->findOne(),
            'Rejected second convert must not create a duplicate Account.'
        );

        $reloadedLead = $em->getRDBRepositoryByClass(Lead::class)->getById($lead->getId());
        $this->assertNotNull($reloadedLead);
        $this->assertSame($origAccountId, $reloadedLead->get('createdAccountId'));
        $this->assertSame($origContactId, $reloadedLead->get('createdContactId'));
        $this->assertSame($origOppId, $reloadedLead->get('createdOpportunityId'));

        // Soft-deleted Lead must be rejected with 404 NotFound even as Admin.
        $deletedLead = $em->createEntity(Lead::ENTITY_TYPE, [
            'firstName' => 'Deleted',
            'lastName' => 'Lead',
            'status' => Lead::STATUS_IN_PROCESS,
        ]);
        $em->removeEntity($deletedLead);

        $caughtNotFound = false;

        try {
            $service->convert(
                $deletedLead->getId(),
                Values::create()->with(Account::ENTITY_TYPE, (object) ['name' => 'GhostAcc-' . $deletedLead->getId()]),
                new Params(skipDuplicateCheck: true)
            );
        } catch (NotFound) {
            $caughtNotFound = true;
        }

        $this->assertTrue($caughtNotFound, 'Soft-deleted Lead must be rejected with NotFound.');
        $this->assertNull(
            $em->getRDBRepositoryByClass(Account::class)
                ->where(['name' => 'GhostAcc-' . $deletedLead->getId()])
                ->findOne()
        );
    }
}
