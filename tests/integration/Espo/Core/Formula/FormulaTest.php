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

namespace tests\integration\Espo\Core\Formula;

use Espo\Core\Acl\Table;
use Espo\Core\Field\DateTimeOptional;
use Espo\Core\Formula\Exceptions\Error;
use Espo\Core\Formula\Exceptions\NotAllowedUsage;
use Espo\Core\Formula\Exceptions\UnsafeFunction;
use Espo\Core\Formula\Manager;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\EntityManager;
use tests\integration\Core\BaseTestCase;

class FormulaTest extends BaseTestCase
{
    public function testCountRelatedAndSumRelated(): void
    {
        $entityManager = $this->getContainer()->getByClass(EntityManager::class);

        $account = $entityManager->getNewEntity('Account');
        $account->set('name', 'test');
        $entityManager->saveEntity($account);

        $contact = $entityManager->getNewEntity('Contact');
        $contact->set('name', 'test');
        $entityManager->saveEntity($contact);

        $opportunity = $entityManager->getNewEntity('Opportunity');
        $opportunity->set([
            'name' => '1',
            'amount' => 10,
            'stage' => 'Closed Won',
            'accountId' => $account->getId()
        ]);
        $entityManager->saveEntity($opportunity);

        $opportunity = $entityManager->getNewEntity('Opportunity');
        $opportunity->set([
            'name' => '2',
            'amount' => 20,
            'stage' => 'Prospecting',
            'accountId' => $account->getId(),
        ]);
        $entityManager->saveEntity($opportunity);

        $opportunity = $entityManager->getNewEntity('Opportunity');
        $opportunity->set([
            'name' => '3',
            'amount' => 40,
            'stage' => 'Closed Won'
        ]);
        $entityManager->saveEntity($opportunity);

        $entityManager->getRelation($contact, 'opportunities')
            ->relate($opportunity);

        $formulaManager = $this->getContainer()->getByClass(Manager::class);

        $script = "entity\countRelated('opportunities')";
        $result = $formulaManager->run($script, $account);
        $this->assertEquals(2, $result);

        $script = "entity\countRelated('opportunities', 'won')";
        $result = $formulaManager->run($script, $account);
        $this->assertEquals(1, $result);

        $script = "entity\sumRelated('opportunities', 'amountConverted')";
        $result = $formulaManager->run($script, $account);
        $this->assertEquals(30, $result);

        $script = "entity\sumRelated('opportunities', 'amountConverted', 'won')";
        $result = $formulaManager->run($script, $account);
        $this->assertEquals(10, $result);

        $script = "entity\sumRelated('opportunities', 'amountConverted', 'won')";
        $result = $formulaManager->run($script, $contact);
        $this->assertEquals(40, $result);
    }

    public function testSumRelated()
    {
        $em = $this->getContainer()->getByClass(EntityManager::class);
        $fm = $this->getContainer()->get('formulaManager');

        $contact1 = $em->createEntity('Contact', [
            'lastName' => '1',
        ]);
        $contact2 = $em->createEntity('Contact', [
            'lastName' => '2',
        ]);

        $em->createEntity('Opportunity', [
            'name' => '1',
            'amount' => 1,
            'stage' => 'Closed Won',
            'contactsIds' => [$contact1->getId(), $contact2->getId()],
        ]);

        $em->createEntity('Opportunity', [
            'name' => '2',
            'amount' => 1,
            'stage' => 'Closed Won',
            'contactsIds' => [$contact1->getId(), $contact2->getId()],
        ]);

        $script = "entity\sumRelated('opportunities', 'amountConverted', 'won')";
        $result = $fm->run($script, $contact1);
        $this->assertEquals(2, $result);
    }

    public function testRecordExists()
    {
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $em->createEntity('Meeting', [
            'status' => 'Held',
        ]);
        $em->createEntity('Meeting', [
            'status' => 'Planned',
        ]);

        $fm = $this->getContainer()->get('formulaManager');

        $script = "record\\exists('Meeting', 'status', 'Held')";
        $result = $fm->run($script);
        $this->assertTrue($result);

        $script = "record\\exists('Meeting', 'status', 'Not Held')";
        $result = $fm->run($script);
        $this->assertFalse($result);

        $script = "record\\exists('Meeting', 'status', list('Held', 'Planned'))";
        $result = $fm->run($script);
        $this->assertTrue($result);

        $script = "record\\exists('Meeting', 'status', list('Not Held'))";
        $result = $fm->run($script);
        $this->assertFalse($result);
    }

    public function testRecordCount()
    {
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $em->createEntity('Meeting', [
            'status' => 'Held',
        ]);
        $em->createEntity('Meeting', [
            'status' => 'Planned',
        ]);

        $fm = $this->getContainer()->get('formulaManager');

        $script = "record\\count('Meeting', 'status', 'Held')";
        $result = $fm->run($script);
        $this->assertEquals(1, $result);

        $script = "record\\count('Meeting', 'status', 'Not Held')";
        $result = $fm->run($script);
        $this->assertEquals(0, $result);

        $script = "record\\count('Meeting', 'status', list('Held', 'Planned'))";
        $result = $fm->run($script);
        $this->assertEquals(2, $result);

        $script = "record\\count('Meeting', 'status', list('Not Held'))";
        $result = $fm->run($script);
        $this->assertEquals(0, $result);


        $script = "record\\count('Meeting', 'planned')";
        $result = $fm->run($script);
        $this->assertEquals(1, $result);
    }

    public function testRecordFindOne()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $m1 = $em->createEntity('Meeting', [
            'name' => '1',
            'status' => 'Held',
        ]);
        $m2 = $em->createEntity('Meeting', [
            'name' => '2',
            'status' => 'Planned',
        ]);
        $m3 = $em->createEntity('Meeting', [
            'name' => '3',
            'status' => 'Held',
        ]);
        $m4 = $em->createEntity('Meeting', [
            'name' => '4',
            'status' => 'Planned',
            'assignedUserId' => '1',
        ]);

        $script = "record\\findOne('Meeting', 'name', 'asc')";
        $result = $fm->run($script);
        $this->assertEquals($m1->getId(), $result);

        $script = "record\\findOne('Meeting', 'name', 'desc')";
        $result = $fm->run($script);
        $this->assertEquals($m4->getId(), $result);

        $script = "record\\findOne('Meeting', 'name', 'asc', 'planned')";
        $result = $fm->run($script);
        $this->assertEquals($m2->getId(), $result);

        $script = "record\\findOne('Meeting', 'name', 'asc', 'status=', 'Planned')";
        $result = $fm->run($script);
        $this->assertEquals($m2->getId(), $result);

        $script = "record\\findOne('Meeting', 'name', 'asc', 'status=', 'Planned', 'assignedUserId=', '1')";
        $result = $fm->run($script);
        $this->assertEquals($m4->getId(), $result);

        $script = "record\\findOne('Meeting', 'name', 'asc', 'status=', 'Not Held')";
        $result = $fm->run($script);
        $this->assertEquals(null, $result);
    }

    public function testRecordFindMany(): void
    {
        $fm = $this->getContainer()->getByClass(Manager::class);
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $m1 = $em->createEntity('Meeting', [
            'name' => '1',
            'status' => 'Held',
        ]);

        $m2 = $em->createEntity('Meeting', [
            'name' => '2',
            'status' => 'Planned',
        ]);

        $m3 = $em->createEntity('Meeting', [
            'name' => '3',
            'status' => 'Held',
        ]);

        $m4 = $em->createEntity('Meeting', [
            'name' => '4',
            'status' => 'Planned',
            'assignedUserId' => '1',
        ]);

        $script = "record\\findMany('Meeting', 2, 'name', null, 'status=', 'Held')";
        $result = $fm->run($script);
        $this->assertEquals([$m1->getId(), $m3->getId()], $result);

        $script = "record\\findMany('Meeting', 2, 'name', true, 'status=', 'Held')";
        $result = $fm->run($script);
        $this->assertEquals([$m3->getId(), $m1->getId()], $result);

        $script = "record\\findMany('Meeting', 1, 'name', 'desc', 'status=', 'Held')";
        $result = $fm->run($script);
        $this->assertEquals([$m3->getId()], $result);

        $script = "record\\findMany('Meeting', 2, 'name', 'ASC', 'planned')";
        $result = $fm->run($script);
        $this->assertEquals([$m2->getId(), $m4->getId()], $result);
    }

    public function testRecordFindRelatedOne1()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $account = $em->createEntity('Account', [
            'name' => 'Test',
        ]);

        $m1 = $em->createEntity('Meeting', [
            'name' => '1',
            'status' => 'Held',
            'parentType' => 'Account',
            'parentId' => $account->getId(),
        ]);
        $m2 = $em->createEntity('Meeting', [
            'name' => '2',
            'status' => 'Planned',
            'parentType' => 'Account',
            'parentId' => $account->getId(),
        ]);
        $m3 = $em->createEntity('Meeting', [
            'name' => '3',
            'status' => 'Held',
            'parentType' => 'Account',
            'parentId' => $account->getId(),
        ]);
        $m4 = $em->createEntity('Meeting', [
            'name' => '4',
            'status' => 'Planned',
            'assignedUserId' => '1',
            'parentType' => 'Account',
            'parentId' => $account->getId(),
        ]);

        $em->createEntity('Contact', [
            'lastName' => '0',
        ]);

        $c1 = $em->createEntity('Contact', [
            'lastName' => '1',
        ]);
        $c2 = $em->createEntity('Contact', [
            'lastName' => '2',
        ]);

        $em->getRelation($account, 'contacts')->relate($c1);
        $em->getRelation($account, 'contacts')->relate($c2);

        $script = "record\\findRelatedOne('Account', '".$account->getId()."', 'meetings', 'name', 'asc')";
        $result = $fm->run($script);
        $this->assertEquals($m1->getId(), $result);

        $script = "record\\findRelatedOne('Account', '".$account->getId()."', 'meetings', 'name', 'desc', 'planned')";
        $result = $fm->run($script);
        $this->assertEquals($m4->getId(), $result);

        $script = "record\\findRelatedOne('Account', '".$account->getId()."', 'meetings', 'name', 'desc', 'held')";
        $result = $fm->run($script);
        $this->assertEquals($m3->getId(), $result);

        $script = "record\\findRelatedOne('Account', '".$account->getId()."', 'meetings', 'name', 'desc', 'status', 'Held')";
        $result = $fm->run($script);
        $this->assertEquals($m3->getId(), $result);

        $script = "record\\findRelatedOne('Account', '".$account->getId()."', 'meetingsPrimary', 'name', 'asc')";
        $result = $fm->run($script);
        $this->assertEquals($m1->getId(), $result);

        $script = "record\\findRelatedOne('Account', '".$account->getId()."', 'contacts', 'name', 'asc')";
        $result = $fm->run($script);
        $this->assertEquals($c1->getId(), $result);

        $script = "record\\findRelatedOne('Account', '".$account->getId()."', 'contacts', 'name', 'asc', 'lastName', '2')";
        $result = $fm->run($script);
        $this->assertEquals($c2->getId(), $result);
    }

    public function testRecordFindRelatedOne2()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $a = $em->createEntity('Account', [
        ]);

        $o = $em->createEntity('Opportunity', [
            'accountId' => $a->getId(),
        ]);

        $script = "record\\findRelatedOne('Opportunity', '".$o->getId()."', 'account')";
        $result = $fm->run($script);
        $this->assertEquals($a->getId(), $result);
    }

    public function testRecordFindRelatedMany()
    {
        $fm = $this->getContainer()->getByClass(Manager::class);
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $a = $em->createEntity('Account', []);
        $c1 = $em->createEntity('Contact', []);
        $c2 = $em->createEntity('Contact', []);

        $o1 = $em->createEntity('Opportunity', [
            'accountId' => $a->getId(),
            'stage' => 'Prospecting',
            'name' => '1',
            'contactsIds' => [$c1->getId()],
        ]);
        $o2 = $em->createEntity('Opportunity', [
            'accountId' => $a->getId(),
            'stage' => 'Closed Won',
            'name' => '2',
            'contactsIds' => [$c1->getId()],
        ]);
        $o3 = $em->createEntity('Opportunity', [
            'accountId' => $a->getId(),
            'stage' => 'Prospecting',
            'name' => '3',
            'contactsIds' => [$c2->getId()],
        ]);

        $em->createEntity('Opportunity', []);

        $script = "record\\findRelatedMany('Account', '".$a->getId()."', 'opportunities', 2, null, null, 'open')";
        $result = $fm->run($script);
        $this->assertIsArray($result);
        $this->assertEquals(2, count($result));
        $this->assertEquals(true, in_array($o1->getId(), $result));
        $this->assertEquals(true, in_array($o3->getId(), $result));

        $script = "record\\findRelatedMany('Account', '".$a->getId()."', 'opportunities', 3)";
        $result = $fm->run($script);
        $this->assertIsArray($result);
        $this->assertEquals(3, count($result));
        $this->assertEquals(true, in_array($o1->getId(), $result));
        $this->assertEquals(true, in_array($o2->getId(), $result));


        $script = "record\\findRelatedMany('Account', '".$a->getId()."', 'opportunities', 3, 'name', 'asc')";
        $result = $fm->run($script);
        $this->assertIsArray($result);
        $this->assertEquals(3, count($result));
        $this->assertEquals([$o1->getId(), $o2->getId(), $o3->getId()], $result);

        $script = "record\\findRelatedMany('Account', '".$a->getId()."', 'opportunities', 3, 'name', 'asc', 'stage=', 'Prospecting')";
        $result = $fm->run($script);
        $this->assertIsArray($result);
        $this->assertEquals([$o1->getId(), $o3->getId()], $result);

        $script = "record\\findRelatedMany('Contact', '{$c1->getId()}', 'opportunities', 10, 'name')";
        $result = $fm->run($script);
        $this->assertIsArray($result);
        $this->assertEquals([$o1->getId(), $o2->getId()], $result);
    }

    public function testRecordAttribute()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $m1 = $em->createEntity('Meeting', [
            'name' => '1',
            'status' => 'Held',
        ]);

        $script = "record\\attribute('Meeting', '".$m1->getId()."', 'name')";
        $result = $fm->run($script);
        $this->assertEquals('1', $result);
    }

    /**
     * @throws Error
     */
    public function testRecordCreateUpdate()
    {
        $em = $this->getEntityManager();
        $fm = $this->getContainer()->getByClass(Manager::class);

        $script = "record\\create('Meeting', 'name', 'test', 'assignedUserId', '1')";
        $id = $fm->run($script);

        $this->assertIsString('string', $id);

        $meeting = $em->getEntityById(Meeting::ENTITY_TYPE, $id);

        $this->assertNotNull($meeting);
        $this->assertEquals('1', $meeting->get('assignedUserId'));

        //

        $script = "record\\update('Meeting', '$id', 'name', 'test-changed', 'assignedUserId', '2')";
        $fm->run($script);

        $meeting = $em->getEntityById(Meeting::ENTITY_TYPE, $id);
        $this->assertEquals('2', $meeting->get('assignedUserId'));

        //

        $script = "
            \$data = object\\create();
            object\\set(\$data, 'name', 'test-1');

            \$id = record\\create('Meeting', \$data);
        ";

        $vars = (object) [];

        $fm->run($script, null, $vars);

        $id2 = $vars->id;

        $this->assertIsString('string', $id2);

        $meeting = $em->getEntityById(Meeting::ENTITY_TYPE, $id2);

        $this->assertNotNull($meeting);
        $this->assertEquals('test-1', $meeting->get('name'));

        //

        $script = "
            \$data = object\\create();
            object\\set(\$data, 'name', 'test-updated');

            record\\update('Meeting', '$id2', \$data);
        ";

        $fm->run($script);

        $meeting = $em->getEntityById(Meeting::ENTITY_TYPE, $id2);
        $this->assertEquals('test-updated', $meeting->get('name'));
    }

    public function testRecordDelete(): void
    {
        $em = $this->getContainer()->getByClass(EntityManager::class);
        $fm = $this->getContainer()->getByClass(Manager::class);

        $entity = $em->createEntity(Meeting::ENTITY_TYPE, ['name' => 'Test']);

        $script = "record\\delete('Meeting', '{$entity->getId()}')";
        $fm->run($script);

        $entity = $em->getEntityById(Meeting::ENTITY_TYPE, $entity->getId());

        $this->assertNull($entity);
    }

    public function testPasswordGenerate()
    {
        $fm = $this->getContainer()->get('formulaManager');

        $script = "password\\generate()";
        $result = $fm->run($script);
        $this->assertTrue(is_string($result));
    }

    public function testPasswordHash()
    {
        $fm = $this->getContainer()->get('formulaManager');

        $script1 = "password\\hash('1')";
        $result1 = $fm->run($script1);

        $script2 = "password\\hash('2')";
        $result2 = $fm->run($script2);

        $this->assertTrue(is_string($result1));

        $this->assertTrue($result1 !== $result2);
    }

    public function testEntityGetLinkColumn()
    {
        $fm = $this->getContainer()->get('formulaManager');
         $em = $this->getContainer()->getByClass(EntityManager::class);

        $lead = $em->createEntity('Lead', []);
        $targetList = $em->createEntity('TargetList', []);

        $em->getRelation($lead, 'targetLists')->relateById($targetList->getId(), [
            'optedOut' => true,
        ]);

        $script = "entity\\getLinkColumn('targetLists', '{$targetList->getId()}', 'optedOut')";

        $result = $fm->run($script, $lead);
        $this->assertTrue($result);


        $em->getRelation($lead, 'targetLists')->relateById($targetList->getId(), [
            'optedOut' => false,
        ]);

        $result = $fm->run($script, $lead);
        $this->assertFalse($result);
    }

    public function testRecordRelate()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $a = $em->createEntity('Account', [
            'name' => '1',
        ]);
        $o = $em->createEntity('Opportunity', [
            'name' => '1',
        ]);

        $script = "record\\relate('Account', '".$a->getId()."', 'opportunities', '".$o->getId()."')";
        $result = $fm->run($script);

        $this->assertTrue($result);
        $this->assertTrue($em->getRelation($a, 'opportunities')->isRelated($o));
    }

    public function testRecordRelate1()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $a = $em->createEntity('Account', [
            'name' => '1',
        ]);
        $o = $em->createEntity('Opportunity', [
            'name' => '1',
        ]);

        $script = "record\\relate('Account', '".$a->getId()."', 'opportunities', list('".$o->getId()."'))";
        $result = $fm->run($script);

        $this->assertTrue($result);
        $this->assertTrue($em->getRelation($a, 'opportunities')->isRelated($o));
    }

    public function testRecordUnrelate()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $a = $em->createEntity('Account', [
            'name' => '1',
        ]);

        $o = $em->createEntity('Opportunity', [
            'name' => '1',
        ]);

        $em->getRelation($a, 'opportunities')->relate($o);

        $script = "record\\unrelate('Account', '".$a->getId()."', 'opportunities', '".$o->getId()."')";
        $result = $fm->run($script);

        $this->assertTrue($result);
        $this->assertFalse($em->getRelation($a, 'opportunities')->isRelated($o));
    }

    public function testRecordRelationColumn()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $a = $em->createEntity('Account', [
            'name' => '1',
        ]);
        $c = $em->createEntity('Contact', [
            'lastName' => '1',
        ]);

        $em->getRelation($a, 'contacts')->relateById($c->getId(), ['role' => 'test']);

        $script = "record\\relationColumn('Account', '{$a->getId()}', 'contacts', '{$c->getId()}', 'role')";
        $result = $fm->run($script);

        $this->assertEquals('test', $result);
    }

    public function testRecordUpdateRelationColumn()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $a = $em->createEntity('Account', [
            'name' => '1',
        ]);
        $c = $em->createEntity('Contact', [
            'lastName' => '1',
        ]);

        $em->getRelation($a, 'contacts')->relateById($c->getId());

        $script = "record\\updateRelationColumn('Account', '{$a->getId()}', 'contacts', '{$c->getId()}', 'role', 'test')";
        $fm->run($script);

        $value = $em->getRelation($a, 'contacts')->getColumnById($c->getId(), 'role');

        $this->assertEquals('test', $value);
    }

    /** @noinspection PhpUnhandledExceptionInspection */
    public function testRecordRelateWithColumnData(): void
    {
        $fm = $this->getContainer()->getByClass(Manager::class);
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $a = $em->createEntity('Account');
        $c = $em->createEntity('Contact');

        $script = "
            \$data = object\\create();
            \$data['role'] = 'Tester';

            record\\relate('Account', '{$a->getId()}', 'contacts', '{$c->getId()}', \$data);
        ";

        $fm->run($script);

        $value = $em->getRelation($a, 'contacts')->getColumnById($c->getId(), 'role');

        $this->assertEquals('Tester', $value);
    }

    public function testExtAccountFindByEmailAddress()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $a1 = $em->createEntity('Account', [
            'name' => '1',
        ]);
        $a2 = $em->createEntity('Account', [
            'name' => '2',
            'emailAddress' => 'a@gmail.com',
        ]);
        $a3 = $em->createEntity('Account', [
            'name' => '3',
            'emailAddress' => 'a@hello-test.com',
        ]);
        $a4 = $em->createEntity('Account', [
            'name' => '4',
            'emailAddress' => 'a@brom.com',
        ]);

        $c2 = $em->createEntity('Contact', [
            'lastName' => '2',
            'emailAddress' => 'c@gmail.com',
            'accountId' => $a2->getId(),
        ]);
        $c4 = $em->createEntity('Contact', [
            'lastName' => '4',
            'emailAddress' => 'c@brom.com',
        ]);

        $script = "ext\\account\\findByEmailAddress('b@hello-test.com')";
        $this->assertEquals($a3->getId(), $fm->run($script));

        $script = "ext\\account\\findByEmailAddress('b@gmail.com')";
        $this->assertEquals(null, $fm->run($script));

        $script = "ext\\account\\findByEmailAddress('c@gmail.com')";
        $this->assertEquals($a2->getId(), $fm->run($script));

        $script = "ext\\account\\findByEmailAddress('b@brom.com')";
        $this->assertEquals($a4->getId(), $fm->run($script));

        $script = "ext\\account\\findByEmailAddress('c@brom.com')";
        $this->assertEquals($a4->getId(), $fm->run($script));

        $script = "ext\\account\\findByEmailAddress('')";
        $this->assertEquals(null, $fm->run($script));
    }

    public function testExtEmailApplyTemplate()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $a = $em->createEntity('Account', [
            'name' => '1',
        ]);

        $c = $em->createEntity('Contact', [
            'lastName' => 'Contact 1',
            'emailAddress' => 'test@tester.com',
        ]);

        $attachment1 = $em->createEntity('Attachment', [
            'name' => 'a1',
            'contents' => '1',
        ]);
        $attachment2 = $em->createEntity('Attachment', [
            'name' => 'a2',
            'contents' => '2',
        ]);

        $emailTemplate = $em->createEntity('EmailTemplate', [
            'name' => '1',
            'subject' => 'Test',
            'body' => 'Test {Account.name} Hello',
            'isHtml' => false,
            'attachmentsIds' => [$attachment2->getId()],
        ]);

        $email = $em->createEntity('Email', [
            'to' => 'test@tester.com',
            'status' => 'Draft',
            'attachmentsIds' => [$attachment1->getId()],
        ]);

        $script = "ext\\email\\applyTemplate('{$email->getId()}', '{$emailTemplate->getId()}', 'Account', '{$a->getId()}')";
        $fm->run($script);

        $email = $em->getEntityById('Email', $email->getId());

        $attachmentsIds = $email->getLinkMultipleIdList('attachments');

        $this->assertEquals('Test', $email->get('name'));
        $this->assertEquals('Test 1 Hello', $email->get('body'));
        $this->assertEquals(false, $email->get('isHtml'));
        $this->assertEquals(2, count($attachmentsIds));

        $case = $em->createEntity('Case', [
            'name' => 'Case 1',
        ]);

        $email = $em->createEntity('Email', [
            'to' => 'test@tester.com',
            'status' => 'Draft',
            'parentId' => $case->getId(),
            'parentType' => 'Case',
        ]);
        $emailTemplate = $em->createEntity('EmailTemplate', [
            'name' => '1',
            'subject' => 'Test',
            'body' => 'Test {Person.name} Hello, {Case.name}',
            'isHtml' => false,
        ]);

        $script = "ext\\email\\applyTemplate('{$email->getId()}', '{$emailTemplate->getId()}')";
        $fm->run($script);

        $email = $em->getEntityById('Email', $email->getId());

        $this->assertEquals('Test', $email->get('name'));
        $this->assertEquals('Test Contact 1 Hello, Case 1', $email->get('body'));
    }

    public function testExtPdfGenerate()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $a = $em->createEntity('Account', [
            'name' => '1',
        ]);

        $template = $em->createEntity('Template', [
            'body' => 'Test {{name}} hello',
            'entityType' => 'Account',
        ]);

        $script = "ext\\pdf\\generate('Account', '{$a->getId()}', '{$template->getId()}', 'test')";
        $id = $fm->run($script);

        $this->assertIsString($id);

        $attachment = $em->getEntityById('Attachment', $id);

        $this->assertNotNull($attachment);
        $this->assertEquals('test.pdf', $attachment->get('name'));
        $this->assertTrue(file_exists('data/upload/' . $attachment->getId()));


        $script = "ext\\pdf\\generate('Account', '{$a->getId()}', '{$template->getId()}', 'test.pdf')";
        $id = $fm->run($script);

        $attachment = $em->getEntityById('Attachment', $id);

        $this->assertEquals('test.pdf', $attachment->get('name'));


        $script = "ext\\pdf\\generate('Account', '{$a->getId()}', '{$template->getId()}')";
        $id = $fm->run($script);

        $attachment = $em->getEntityById('Attachment', $id);

        $this->assertEquals('1.pdf', $attachment->get('name'));
    }

    public function testR9F1ExtPdfGenerateBlocksRestrictedSystemEntitiesAndStripsSecretFilename(): void
    {
        $fm = $this->getContainer()->get('formulaManager');
        $em = $this->getContainer()->getByClass(EntityManager::class);

        // 1. AuthToken (systemWriteForbidden) must be blocked by ext\pdf\generate so live session tokens cannot be exfiltrated.
        $user = $em->createEntity('User', [
            'userName' => 'r9f1_formula_user',
            'lastName' => 'FormulaUser',
            'apiKey' => 'R9F1_FORMULA_API_KEY_SECRET',
            'type' => 'api',
        ]);
        $authToken = $em->createEntity('AuthToken', [
            'token' => 'r9f1_live_session_token_value',
            'hash' => 'r9f1_live_session_hash_value',
            'secret' => 'r9f1_live_session_secret_value',
            'userId' => $user->getId(),
            'isActive' => true,
        ]);
        $authTokenTpl = $em->createEntity('Template', [
            'name' => 'R9F1 AuthToken Tpl',
            'entityType' => 'AuthToken',
            'body' => 'Token',
            'filename' => '{{token}}_{{hash}}_{{secret}}',
        ]);

        $blockedAuthToken = false;
        try {
            $fm->run("ext\\pdf\\generate('AuthToken', '{$authToken->getId()}', '{$authTokenTpl->getId()}')");
        } catch (\Espo\Core\Formula\Exceptions\NotAllowedUsage) {
            $blockedAuthToken = true;
        }
        $this->assertTrue($blockedAuthToken, 'R9-F1: ext\\pdf\\generate must block AuthToken via SystemRestriction.');

        // 2. AppSecret (systemWriteForbidden) must also be blocked.
        $appSecret = $em->createEntity('AppSecret', [
            'name' => 'r9f1_formula_secret',
            'value' => 'R9F1_FORMULA_APP_SECRET_VAL',
        ]);
        $appSecretTpl = $em->createEntity('Template', [
            'name' => 'R9F1 AppSecret Formula Tpl',
            'entityType' => 'AppSecret',
            'body' => 'Secret',
            'filename' => '{{value}}',
        ]);
        $blockedAppSecret = false;
        try {
            $fm->run("ext\\pdf\\generate('AppSecret', '{$appSecret->getId()}', '{$appSecretTpl->getId()}')");
        } catch (\Espo\Core\Formula\Exceptions\NotAllowedUsage) {
            $blockedAppSecret = true;
        }
        $this->assertTrue($blockedAppSecret, 'R9-F1: ext\\pdf\\generate must block AppSecret via SystemRestriction.');

        // 3. Allowed entity (User): apiKey must NOT leak into Attachment.name, and custom 4th arg filename must be sanitized.
        $userTpl = $em->createEntity('Template', [
            'name' => 'R9F1 User Formula Tpl',
            'entityType' => 'User',
            'body' => '<p>{{userName}}</p>',
            'filename' => 'u_{{userName}}_{{apiKey}}',
        ]);
        $attId = $fm->run("ext\\pdf\\generate('User', '{$user->getId()}', '{$userTpl->getId()}')");
        $this->assertIsString($attId);
        $att = $em->getEntityById('Attachment', $attId);
        $this->assertNotNull($att);
        $this->assertStringNotContainsString(
            'R9F1_FORMULA_API_KEY_SECRET',
            (string) $att->get('name'),
            'R9-F1: ext\\pdf\\generate must not leak User.apiKey in Attachment.name.'
        );

        // 4. Positive control: normal Account PDF generation with inline template image continues working.
        $account = $em->createEntity('Account', ['name' => 'R9F1 Positive Account']);
        $acctTpl = $em->createEntity('Template', [
            'name' => 'R9F1 Account Positive Tpl',
            'entityType' => 'Account',
            'body' => '<p>{{name}}</p>',
            'filename' => 'acct_{{name}}',
        ]);
        $posAttId = $fm->run("ext\\pdf\\generate('Account', '{$account->getId()}', '{$acctTpl->getId()}')");
        $this->assertIsString($posAttId);
        $posAtt = $em->getEntityById('Attachment', $posAttId);
        $this->assertNotNull($posAtt);
        $this->assertSame('acct_R9F1_Positive_Account.pdf', $posAtt->get('name'));
    }

    public function testEnvUserAttribute()
    {
        $fm = $this->getContainer()->get('formulaManager');
        $user = $this->getContainer()->get('user');

        $script = "env\\userAttribute('id')";
        $id = $fm->run($script);
        $this->assertEquals($id, $user->getId());
    }

    public function testCalendarUserBusy(): void
    {
        $fm = $this->getContainer()->getByClass(Manager::class);
        $user = $this->getContainer()->getByClass(User::class);
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $dateStart = DateTimeOptional::createNow();
        $dateEnd = $dateStart->addHours(1);

        /** @var Meeting $meeting */
        $meeting = $em->getRDBRepositoryByClass(Meeting::class)->getNew();

        $meeting
            ->setDateStart($dateStart)
            ->setDateEnd($dateEnd)
            ->setAssignedUserId($user->getId());

        $em->saveEntity($meeting);

        $script = sprintf(
            "ext\\calendar\\userIsBusy('%s', '%s', '%s')",
            $user->getId(),
            $dateStart->toString(),
            $dateEnd->toString()
        );
        $this->assertTrue($fm->run($script));

        $script = sprintf(
            "ext\\calendar\\userIsBusy('%s', '%s', '%s')",
            $user->getId(),
            $dateStart->addHours(-1)->toString(),
            $dateEnd->addHours(1)->toString()
        );
        $this->assertTrue($fm->run($script));

        $script = sprintf(
            "ext\\calendar\\userIsBusy('%s', '%s', '%s')",
            $user->getId(),
            $dateStart->addDays(-1)->toString(),
            $dateEnd->addDays(-1)->toString()
        );
        $this->assertFalse($fm->run($script));

        $script = sprintf(
            "ext\\calendar\\userIsBusy('%s', '%s', '%s', '%s', '%s')",
            $user->getId(),
            $dateStart->toString(),
            $dateEnd->toString(),
            $meeting->getEntityType(),
            $meeting->getId()
        );
        $this->assertFalse($fm->run($script));
    }

    public function testIsRelated(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getContainer()->getByClass(Manager::class);

        $account = $em->createEntity(Account::ENTITY_TYPE, []);
        $opp = $em->createEntity(Opportunity::ENTITY_TYPE, []);

        $em
            ->getRDBRepositoryByClass(Account::class)
            ->getRelation($account, 'opportunities')
            ->relate($opp);

        $script = sprintf(
            "entity\\isRelated('opportunities', '%s')",
            $opp->getId()
        );

        /** @noinspection PhpUnhandledExceptionInspection */
        $this->assertTrue($fm->run($script, $account));
    }

    public function testAcl(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getContainer()->getByClass(Manager::class);

        $user = $this->createUser('test', [
            'massUpdatePermission' => Table::LEVEL_YES,
            'data' => [
                Account::ENTITY_TYPE => [
                    'create' => Table::LEVEL_NO,
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_OWN,
                    'delete' => Table::LEVEL_NO,
                ],
            ],
        ]);

        $account1 = $em->createEntity(Account::ENTITY_TYPE, [
            'assignedUserId' => $user->getId(),
        ]);

        $account2 = $em->createEntity(Account::ENTITY_TYPE);

        $script = "ext\\acl\\checkEntity('{$user->getId()}', 'Account', '{$account2->getId()}')";
        /** @noinspection PhpUnhandledExceptionInspection */
        $this->assertTrue($fm->run($script));

        $script = "ext\\acl\\checkEntity('{$user->getId()}', 'Account', '{$account1->getId()}', 'edit')";
        /** @noinspection PhpUnhandledExceptionInspection */
        $this->assertTrue($fm->run($script));

        $script = "ext\\acl\\checkEntity('{$user->getId()}', 'Account', '{$account2->getId()}', 'edit')";
        /** @noinspection PhpUnhandledExceptionInspection */
        $this->assertFalse($fm->run($script));

        $script = "ext\\acl\\checkScope('{$user->getId()}', 'Account')";
        /** @noinspection PhpUnhandledExceptionInspection */
        $this->assertTrue($fm->run($script));

        $script = "ext\\acl\\checkScope('{$user->getId()}', 'Account', 'delete')";
        /** @noinspection PhpUnhandledExceptionInspection */
        $this->assertFalse($fm->run($script));

        $script = "ext\\acl\\getLevel('{$user->getId()}', 'Account', 'delete')";
        /** @noinspection PhpUnhandledExceptionInspection */
        $this->assertEquals(Table::LEVEL_NO, $fm->run($script));

        $script = "ext\\acl\\getLevel('{$user->getId()}', 'Account', 'read')";
        /** @noinspection PhpUnhandledExceptionInspection */
        $this->assertEquals(Table::LEVEL_ALL, $fm->run($script));

        $script = "ext\\acl\\getPermissionLevel('{$user->getId()}', 'massUpdate')";
        /** @noinspection PhpUnhandledExceptionInspection */
        $this->assertEquals(Table::LEVEL_YES, $fm->run($script));
    }

    public function testSafe(): void
    {
        $fm = $this->getContainer()->getByClass(Manager::class);

        $script = "record\\create('Account')";

        $this->expectException(UnsafeFunction::class);

        /** @noinspection PhpUnhandledExceptionInspection */
        $fm->runSafe($script);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testFilterWhere(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getContainer()->getByClass(Manager::class);

        $account1 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'a1']);

        $em->createEntity(Account::ENTITY_TYPE, ['name' => 'a2']);

        $contact1 = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'c1_1',
            'accountId' => $account1->getId(),
        ]);

        $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'c1_2',
            'accountId' => $account1->getId(),
        ]);

        $em->createEntity(Opportunity::ENTITY_TYPE, [
            'accountId' => $account1->getId(),
            'amount' => 100.0,
            'name' => 'o1_1',
        ]);

        $em->createEntity(Opportunity::ENTITY_TYPE, [
            'accountId' => $account1->getId(),
            'amount' => 150.0,
            'name' => 'o1_2',
        ]);

        $script = "
            \$where = object\create(\$w);
            \$where['type'] = 'and';
            \$where['value'] = list(
                (
                    \$item1 = object\create();
                    \$item1['type'] = 'equals';
                    \$item1['attribute'] = 'name';
                    \$item1['value'] = 'a1';
                    \$item1;
                )
            );

            record\\findMany('Account', 2, null, null, \$where);
        ";
        $result = $fm->run($script);
        $this->assertEquals([$account1->getId()], $result);

        $script = "
            \$where = object\create(\$w);
            \$where['type'] = 'and';
            \$where['value'] = list(
                (
                    \$item1 = object\create();
                    \$item1['type'] = 'equals';
                    \$item1['attribute'] = 'name';
                    \$item1['value'] = 'a1';
                    \$item1;
                )
            );

            record\\findOne('Account', null, null, \$where);
        ";
        $result = $fm->run($script);
        $this->assertEquals($account1->getId(), $result);

        $script = "
            \$where = object\create(\$w);
            \$where['type'] = 'and';
            \$where['value'] = list(
                (
                    \$item1 = object\create();
                    \$item1['type'] = 'equals';
                    \$item1['attribute'] = 'name';
                    \$item1['value'] = 'a1';
                    \$item1;
                )
            );

            record\\exists('Account', \$where);
        ";
        $result = $fm->run($script);
        $this->assertTrue($result);

        $script = "
            \$where = object\create(\$w);
            \$where['type'] = 'and';
            \$where['value'] = list(
                (
                    \$item1 = object\create();
                    \$item1['type'] = 'equals';
                    \$item1['attribute'] = 'name';
                    \$item1['value'] = 'a1';
                    \$item1;
                )
            );

            record\\count('Account', \$where);
        ";
        $result = $fm->run($script);
        $this->assertEquals(1, $result);

        $script = "
            \$item = object\create();
            \$item['type'] = 'equals';
            \$item['attribute'] = 'lastName';
            \$item['value'] = 'c1_1';
            \$item;

            record\\findRelatedOne('Account', '{$account1->getId()}', 'contacts', null, null, \$item);
        ";
        $result = $fm->run($script);
        $this->assertEquals($contact1->getId(), $result);

        $script = "
            \$item = object\create();
            \$item['type'] = 'equals';
            \$item['attribute'] = 'lastName';
            \$item['value'] = 'c1_1';
            \$item;

            record\\findRelatedMany('Account', '{$account1->getId()}', 'contacts', 2, null, null, \$item);
        ";
        $result = $fm->run($script);
        $this->assertEquals([$contact1->getId()], $result);

        $script = "
            \$item = object\create();
            \$item['type'] = 'equals';
            \$item['attribute'] = 'lastName';
            \$item['value'] = 'c1_1';
            \$item;

            entity\\countRelated('contacts', \$item);
        ";
        $result = $fm->run($script, $account1);
        $this->assertEquals(1, $result);

        $script = "
            \$item = object\create();
            \$item['type'] = 'equals';
            \$item['attribute'] = 'name';
            \$item['value'] = 'o1_1';
            \$item;

            entity\\sumRelated('opportunities', 'amount', \$item);
        ";
        $result = $fm->run($script, $account1);
        $this->assertEquals(100.0, $result);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRestrictedRead(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getContainer()->getByClass(Manager::class);

        $user = $em->createEntity(User::ENTITY_TYPE);
        $userId = $user->getId();

        $script = "record\\attribute('User', '$userId', 'password')";
        $thrown = false;
        try {
            $fm->run($script);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "record\\attribute('User', '$userId', 'userDataId')";
        $thrown = false;
        try {
            $fm->run($script);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRestrictedWrite(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getContainer()->getByClass(Manager::class);

        $user = $em->createEntity(User::ENTITY_TYPE);
        $userId = $user->getId();

        $script = "record\\update('User', '$userId', 'userDataId', '1')";
        $thrown = false;
        try {
            $fm->run($script);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testEntityFunctions(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getContainer()->getByClass(Manager::class);

        $account = $em->createEntity('Account');
        /** @var Contact $contact */
        $contact = $em->createEntity('Contact', ['accountId' => $account->getId()]);
        $team = $em->createEntity('Team');

        //

        $script = "entity\\addLinkMultipleId('teams', '{$team->getId()}')";
        $fm->run($script, $account);

        $this->assertEquals([$team->getId()], $account->get('teamsIds'));

        //

        $script = "entity\\hasLinkMultipleId('teams', '{$team->getId()}')";
        $result = $fm->run($script, $account);

        $this->assertTrue($result);

        //

        $script = "entity\\removeLinkMultipleId('teams', '{$team->getId()}')";
        $fm->run($script, $account);

        $this->assertEquals([], $account->get('teamsIds'));

        //

        $script = "entity\\clearAttribute('teamsIds')";
        $fm->run($script, $account);

        $this->assertFalse($account->has('teamsIds'));

        //

        $script = "entity\\setLinkMultipleColumn('accounts', '{$account->getId()}', 'role', 'Tester')";
        $fm->run($script, $contact);

        $this->assertEquals('Tester', $contact->getLinkMultipleColumn('accounts', 'role', $account->getId()));

        //

        $em->saveEntity($contact);

        $script = "entity\\getLinkColumn('accounts', '{$account->getId()}', 'role')";
        $value = $fm->run($script, $contact);

        $this->assertEquals('Tester', $value);

        //

        $script = "entity\\countRelated('accounts')";
        $value = $fm->run($script, $contact);

        $this->assertEquals(1, $value);

        //

        $script = "entity\\isRelated('accounts', '{$account->getId()}')";
        $value = $fm->run($script, $contact);

        $this->assertTrue($value);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSystemRestriction(): void
    {
        $fm = $this->getContainer()->getByClass(Manager::class);
        $user = $this->getContainer()->getByClass(User::class);

        //

        $script = "
            record\\findOne('User', 'password', 'ASC');
        ";

        $thrown = false;
        try {
            $fm->run($script);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            record\\findOne('User', null, null, 'password', '1');
        ";

        $thrown = false;
        try {
            $fm->run($script);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            record\\findMany('User', 1, null, null, 'password', '1');
        ";

        $thrown = false;
        try {
            $fm->run($script);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            \$item = object\\create();
            \$item['attribute'] = 'password';
            \$item['type'] = 'equals';
            \$item['value'] = '1';

            record\\findOne('User', null, null, \$item);
        ";

        $thrown = false;
        try {
            $fm->run($script);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            record\\findRelatedOne('User', '{$user->getId()}', 'userData');
        ";

        $thrown = false;
        try {
            $fm->run($script);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            record\\findRelatedMany('User', '{$user->getId()}', 'userData', 1);
        ";

        $thrown = false;
        try {
            $fm->run($script);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            entity\\countRelated('userData');
        ";

        $thrown = false;
        try {
            $fm->run($script, $user);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            entity\\sumRelated('userData', 'id');
        ";

        $thrown = false;
        try {
            $fm->run($script, $user);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            \$a = password;
        ";

        $thrown = false;
        try {
            $fm->run($script, $user);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            authLogRecordId = '1';
        ";

        $thrown = false;
        try {
            $fm->run($script, $user);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            \$a = entity\\attribute('password');
        ";

        $thrown = false;
        try {
            $fm->run($script, $user);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            \$a = record\\attribute('User', '{$user->getId()}', 'password');
        ";

        $thrown = false;
        try {
            $fm->run($script);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            record\\fetch('User', '{$user->getId()}');
        ";

        $data = $fm->run($script);

        $this->assertFalse(property_exists($data, 'password'));
        $this->assertTrue(property_exists($data, 'name'));

        //

        $script = "
            record\\update('User', '{$user->getId()}', 'authLogRecordId' , '1');
        ";

        $thrown = false;
        try {
            $fm->run($script, $user);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            \$data = object\\create();
            record\\create('Job', \$data);
        ";

        $thrown = false;
        try {
            $fm->run($script, $user);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //


        $script = "
            \$data = object\\create();
            record\\create('Extension', \$data);
        ";

        $thrown = false;
        try {
            $fm->run($script, $user);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            \$data = object\\create();
            \$data['id'] = 10.1;
            record\\create('Account', \$data);
        ";

        $thrown = false;
        try {
            $fm->run($script, $user);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            \$data = object\\create();
            \$data['id'] = 'a/b';
            record\\create('Account', \$data);
        ";

        $thrown = false;
        try {
            $fm->run($script, $user);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertTrue($thrown);

        //

        $script = "
            \$data = object\\create();
            \$data['id'] = 'abc';
            record\\create('Account', \$data);
        ";

        $thrown = false;
        try {
            $fm->run($script, $user);
        } catch (NotAllowedUsage) {
            $thrown = true;
        }

        $this->assertFalse($thrown);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRecordUpdateIdRestriction(): void
    {
        $fm = $this->getContainer()->getByClass(Manager::class);
        $em = $this->getEntityManager();

        $script = <<<EOF
            \$data = object\create();
            \$data['lastName'] = 'Test';

            \$id = record\create('Lead', \$data);

            \$data['id'] = 'bad';

            record\update('Lead', \$id, \$data);

            \$id;
            EOF;

        $id = $fm->run($script);

        $lead = $em->getRDBRepositoryByClass(Lead::class)->getById($id);
        $this->assertNotNull($lead);
        $this->assertNotEquals('bad', $lead->getId());
    }

    public function testB1iFormulaBlocksPasswordAndIntegrationExternalAccountSecrets(): void
    {
        $fm = $this->getContainer()->getByClass(Manager::class);
        $em = $this->getEntityManager();

        $user = $this->createUser(['userName' => 'b1i_formula_user'], []);
        $eaId = 'Google__' . $user->getId();
        $ea = $em->getRDBRepositoryByClass(\Espo\Entities\ExternalAccount::class)->getById($eaId);
        $ea->set([
            'enabled' => true,
            'isLocked' => false,
            'data' => (object) [
                'accessToken' => 'b1i-formula-secret-access',
                'refreshToken' => 'b1i-formula-secret-refresh',
            ],
        ]);
        $em->saveEntity($ea);

        $google = $em->getRDBRepositoryByClass(\Espo\Entities\Integration::class)->getById('Google');
        $google->set([
            'id' => 'Google',
            'enabled' => true,
            'clientSecret' => 'b1i-formula-google-secret',
        ]);
        $em->saveEntity($google);

        $provider = $em->createEntity(\Espo\Entities\AuthenticationProvider::ENTITY_TYPE, [
            'name' => 'B1i Formula OIDC',
            'method' => 'Oidc',
            'oidcClientId' => 'b1i-formula-cid',
            'oidcClientSecret' => 'b1i-formula-oidc-secret',
        ]);

        $pcr = $em->createEntity(\Espo\Entities\PasswordChangeRequest::ENTITY_TYPE, [
            'requestId' => 'b1i-formula-pcr-' . bin2hex(random_bytes(6)),
            'userId' => $user->getId(),
            'url' => 'https://example.test/?id=secret',
        ]);

        // 1. record\attribute must throw NotAllowedUsage on Integration/ExternalAccount secrets, data, password & PCR token.
        $blockedScripts = [
            "record\\attribute('ExternalAccount', '{$eaId}', 'accessToken')",
            "record\\attribute('ExternalAccount', '{$eaId}', 'refreshToken')",
            "record\\attribute('ExternalAccount', '{$eaId}', 'data')",
            "record\\attribute('Integration', 'Google', 'clientSecret')",
            "record\\attribute('Integration', 'Google', 'data')",
            "record\\attribute('AuthenticationProvider', '{$provider->getId()}', 'oidcClientSecret')",
            "record\\attribute('PasswordChangeRequest', '{$pcr->getId()}', 'requestId')",
            "record\\attribute('PasswordChangeRequest', '{$pcr->getId()}', 'url')",
            "record\\findOne('ExternalAccount', null, null, 'data', 'x')",
        ];

        foreach ($blockedScripts as $script) {
            $blocked = false;
            try {
                $fm->run($script);
            } catch (NotAllowedUsage) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "B1i/QA-HIGH-2: Formula script must throw NotAllowedUsage: {$script}"
            );
        }

        // 2. record\fetch must strip secrets/data/passwords while keeping safe declared fields.
        $fetchedEa = $fm->run("record\\fetch('ExternalAccount', '{$eaId}')");
        $this->assertIsObject($fetchedEa);
        $this->assertFalse(property_exists($fetchedEa, 'accessToken'), 'B1i: record\\fetch(ExternalAccount) must omit accessToken.');
        $this->assertFalse(property_exists($fetchedEa, 'refreshToken'), 'B1i: record\\fetch(ExternalAccount) must omit refreshToken.');
        $this->assertFalse(property_exists($fetchedEa, 'data'), 'B1i: record\\fetch(ExternalAccount) must omit data.');
        $this->assertSame($eaId, $fetchedEa->id ?? null);

        $fetchedInt = $fm->run("record\\fetch('Integration', 'Google')");
        $this->assertIsObject($fetchedInt);
        $this->assertFalse(property_exists($fetchedInt, 'clientSecret'), 'B1i: record\\fetch(Integration) must omit clientSecret.');
        $this->assertFalse(property_exists($fetchedInt, 'data'), 'B1i: record\\fetch(Integration) must omit data.');

        $fetchedAp = $fm->run("record\\fetch('AuthenticationProvider', '{$provider->getId()}')");
        $this->assertIsObject($fetchedAp);
        $this->assertFalse(property_exists($fetchedAp, 'oidcClientSecret'), 'B1i: record\\fetch(AuthenticationProvider) must omit oidcClientSecret.');
        $this->assertSame('B1i Formula OIDC', $fetchedAp->name ?? null);
    }

    public function testB1jFormulaBlocksSuperAdminAndSystemUserMutations(): void
    {
        $fm = $this->getContainer()->getByClass(Manager::class);
        $em = $this->getEntityManager();

        $superAdmin = $this->createUser([
            'userName' => 'b1j_super_admin_target',
            'type' => User::TYPE_SUPER_ADMIN,
            'password' => 'SuperAdminInitialPass123!',
        ]);
        $initialPassword = $superAdmin->get('password');
        $team = $em->createEntity('Team', ['name' => 'B1j Formula Target Team']);

        // 1. record\update on super-admin password/email/isActive must throw NotAllowedUsage.
        $updateBlocked = false;
        try {
            $fm->run("record\\update('User', '{$superAdmin->getId()}', 'password', '\$2y\$10\$b1jEvilHashOverwrite')");
        } catch (NotAllowedUsage) {
            $updateBlocked = true;
        }
        $this->assertTrue(
            $updateBlocked,
            'B1j/AF-02: Formula record\\update must block mutating super-admin password.'
        );
        $reloadedSa = $em->getEntityById(User::ENTITY_TYPE, $superAdmin->getId());
        $this->assertSame($initialPassword, $reloadedSa->get('password'));

        // 2. record\create super-admin (including case/whitespace variants) must throw NotAllowedUsage.
        foreach (['super-admin', 'SUPER-ADMIN', ' super-admin ', 'SYSTEM'] as $restrictedType) {
            $createBlocked = false;
            try {
                $fm->run("record\\create('User', 'userName', 'b1j_rogue_sa_" . md5($restrictedType) . "', 'type', '{$restrictedType}')");
            } catch (NotAllowedUsage) {
                $createBlocked = true;
            }
            $this->assertTrue(
                $createBlocked,
                "B1j/AF-02: Formula record\\create must block creating restricted user type '{$restrictedType}'."
            );
        }

        // 2b. Direct EmailAddress / PhoneNumber writes on super-admin linked records (2FA hijack vector) must be blocked.
        $saEmailEntity = $em->createEntity(\Espo\Entities\EmailAddress::ENTITY_TYPE, [
            'name' => 'b1j-sa-email@example.test',
        ]);
        $saPhoneEntity = $em->createEntity(\Espo\Entities\PhoneNumber::ENTITY_TYPE, [
            'name' => '+15550109999',
        ]);
        $em->getRDBRepository(User::ENTITY_TYPE)->getRelation($superAdmin, 'emailAddresses')->relate($saEmailEntity);
        $em->getRDBRepository(User::ENTITY_TYPE)->getRelation($superAdmin, 'phoneNumbers')->relate($saPhoneEntity);
        foreach ([
            "record\\update('EmailAddress', '{$saEmailEntity->getId()}', 'name', 'attacker@evil.test')",
            "record\\delete('EmailAddress', '{$saEmailEntity->getId()}')",
            "record\\update('PhoneNumber', '{$saPhoneEntity->getId()}', 'name', '+15559990000')",
            "record\\delete('PhoneNumber', '{$saPhoneEntity->getId()}')",
        ] as $epScript) {
            $epBlocked = false;
            try {
                $fm->run($epScript);
            } catch (NotAllowedUsage) {
                $epBlocked = true;
            }
            $this->assertTrue(
                $epBlocked,
                "B1j/AF-02: Formula must block direct EmailAddress/PhoneNumber mutation: {$epScript}"
            );
        }
        $formulaServiceEp = $this->getInjectableFactory()->create(\Espo\Tools\Formula\Service::class);
        $epRunRes = $formulaServiceEp->run(
            "name = 'attacker@evil.test';",
            \Espo\Core\Field\LinkParent::create(\Espo\Entities\EmailAddress::ENTITY_TYPE, $saEmailEntity->getId())
        );
        $this->assertFalse(
            $epRunRes->isSuccess(),
            'B1j/AF-02: Tools\\Formula\\Service::run() must block mutating EmailAddress.'
        );
        $this->assertSame(
            'b1j-sa-email@example.test',
            $em->getEntityById(\Espo\Entities\EmailAddress::ENTITY_TYPE, $saEmailEntity->getId())->get('name')
        );

        // 3. record\relate, record\unrelate, record\updateRelationColumn, and direct pivot-table
        //    writes involving super-admin (both directions) must throw NotAllowedUsage.
        foreach ([
            "record\\relate('User', '{$superAdmin->getId()}', 'teams', '{$team->getId()}')",
            "record\\relate('Team', '{$team->getId()}', 'users', '{$superAdmin->getId()}')",
            "record\\unrelate('User', '{$superAdmin->getId()}', 'teams', '{$team->getId()}')",
            "record\\unrelate('Team', '{$team->getId()}', 'users', '{$superAdmin->getId()}')",
            "record\\updateRelationColumn('User', '{$superAdmin->getId()}', 'teams', '{$team->getId()}', 'role', 'x')",
            "record\\updateRelationColumn('Team', '{$team->getId()}', 'users', '{$superAdmin->getId()}', 'role', 'x')",
            "record\\create('TeamUser', 'teamId', '{$team->getId()}', 'userId', '{$superAdmin->getId()}')",
            "record\\create('EntityEmailAddress', 'entityType', 'User', 'entityId', '{$superAdmin->getId()}')",
        ] as $relScript) {
            $relBlocked = false;
            try {
                $fm->run($relScript);
            } catch (NotAllowedUsage) {
                $relBlocked = true;
            }
            $this->assertTrue(
                $relBlocked,
                "B1j/AF-02: Formula must block super-admin relation/pivot mutation: {$relScript}"
            );
        }

        // 4. Tools\Formula\Service::run() targeting super-admin must wire SystemRestriction and reject
        //    both direct assignment and EntityGroup link-multiple mutations.
        $formulaService = $this->getInjectableFactory()->create(\Espo\Tools\Formula\Service::class);
        $srProp = new \ReflectionProperty($formulaService, 'systemRestriction');
        $this->assertInstanceOf(
            \Espo\Core\Acl\SystemRestriction::class,
            $srProp->getValue($formulaService),
            'B1j/AF-02: Binding.php must wire SystemRestriction into Tools\\Formula\\Service.'
        );
        $runRes = $formulaService->run(
            "password = '\$2y\$10\$b1jSandboxEvilHash';",
            \Espo\Core\Field\LinkParent::create(User::ENTITY_TYPE, $superAdmin->getId())
        );
        $this->assertFalse(
            $runRes->isSuccess(),
            'B1j/AF-02: Tools\\Formula\\Service::run() must reject mutating super-admin target entity.'
        );
        $runResLink = $formulaService->run(
            "entity\\addLinkMultipleId('teams', '{$team->getId()}');",
            \Espo\Core\Field\LinkParent::create(User::ENTITY_TYPE, $superAdmin->getId())
        );
        $this->assertFalse(
            $runResLink->isSuccess(),
            'B1j/AF-02: Tools\\Formula\\Service::run() must reject entity\\addLinkMultipleId on super-admin.'
        );
        $reloadedSa2 = $em->getEntityById(User::ENTITY_TYPE, $superAdmin->getId());
        $this->assertSame($initialPassword, $reloadedSa2->get('password'));
        $this->assertFalse(
            $em->getRDBRepositoryByClass(User::class)
                ->getRelation($reloadedSa2, 'teams')
                ->isRelated($team),
            'B1j/AF-02: Super-admin teams relation must remain untouched.'
        );
    }

    public function testB1jFormulaBlocksWhereLogicalOperatorInjectionAndRelatedForeignSecretBypass(): void
    {
        $fm = $this->getContainer()->getByClass(Manager::class);
        $em = $this->getEntityManager();

        $provider = $em->createEntity(\Espo\Entities\AuthenticationProvider::ENTITY_TYPE, [
            'name' => 'B1j OIDC Oracle Target',
            'method' => 'Oidc',
            'oidcClientId' => 'b1j-oracle-cid',
            'oidcClientSecret' => 'b1j-oidc-secret-xyz789',
        ]);

        $oauthProvider = $em->createEntity('OAuthProvider', [
            'name' => 'B1j OAuth Provider',
            'clientId' => 'b1j-op-cid',
            'clientSecret' => 'b1j-op-secret',
            'authorizationEndpoint' => 'https://idp.example.test/auth',
            'tokenEndpoint' => 'https://idp.example.test/token',
        ]);
        $em->createEntity('OAuthAccount', [
            'name' => 'B1j OAuth Account',
            'providerId' => $oauthProvider->getId(),
            'accessToken' => 'b1j-oauth-acc-token-999',
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'B1j Positive Account',
        ]);

        // All logical-operator complex-expression injections, numeric-key injections,
        // subquery operators, foreign-entity secret filters, and object-filter bypasses must throw NotAllowedUsage.
        $blockedScripts = [
            "record\\exists('AuthenticationProvider', 'AND', list(\"LIKE:(oidcClientSecret, 'b1j-oidc-%')\"))",
            "record\\count('AuthenticationProvider', 'OR', list(\"LIKE:(oidcClientSecret, 'b1j-oidc-%')\"))",
            "record\\findOne('AuthenticationProvider', null, null, 'AND', list(\"LIKE:(oidcClientSecret, 'b1j-oidc-%')\"))",
            "record\\findMany('AuthenticationProvider', 5, null, null, 'NOT', list(\"LIKE:(oidcClientSecret, 'nope%')\"))",
            "record\\findOne('AuthenticationProvider', null, null, '0', \"LIKE:(oidcClientSecret, 'b1j-oidc-%')\")",
            "record\\exists('AuthenticationProvider', 'id=s', object\\create())",
            "record\\findRelatedMany('OAuthProvider', '{$oauthProvider->getId()}', 'accounts', 10, null, null, 'accessToken*', 'b1j-oauth-%')",
            "record\\findRelatedOne('OAuthProvider', '{$oauthProvider->getId()}', 'accounts', null, null, 'accessToken*', 'b1j-oauth-%')",
            "\$f = object\\create(); \$f['type'] = 'like'; \$f['attribute'] = 'accounts.access_token'; \$f['value'] = 'b1j-oauth-%'; record\\exists('OAuthProvider', \$f)",
            "\$f = object\\create(); \$f['type'] = 'like'; \$f['attribute'] = 'accounts.AccessToken'; \$f['value'] = 'b1j-oauth-%'; record\\exists('OAuthProvider', \$f)",
            "\$f = object\\create(); \$f['type'] = 'like'; \$f['attribute'] = 'createdBy.password!'; \$f['value'] = '%'; record\\exists('Account', \$f)",
            "\$f = object\\create(); \$f['type'] = 'expression'; \$f['attribute'] = \"LIKE:(oidcClientSecret, 'b1j-%')\"; record\\exists('AuthenticationProvider', \$f)",
            "\$f = object\\create(); \$f['type'] = 'subQueryIn'; \$f['value'] = list(); record\\exists('AuthenticationProvider', \$f)",
        ];

        foreach ($blockedScripts as $script) {
            $blocked = false;
            try {
                $fm->run($script);
            } catch (NotAllowedUsage) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "B1j/AF-03: Formula query must throw NotAllowedUsage: {$script}"
            );
        }

        // entity\sumRelated must reject complex expressions, dotted paths, unknown & secret/password attributes.
        foreach ([
            "entity\\sumRelated('accounts', \"IF:(LIKE:(accessToken, 'b1j-%'), 1, 0)\")",
            "entity\\sumRelated('accounts', 'accessToken')",
            "entity\\sumRelated('accounts', 'provider.clientSecret')",
        ] as $sumScript) {
            $sumBlocked = false;
            try {
                $fm->run($sumScript, $oauthProvider);
            } catch (NotAllowedUsage) {
                $sumBlocked = true;
            }
            $this->assertTrue(
                $sumBlocked,
                "B1j/QA-CRIT-1: entity\\sumRelated must throw NotAllowedUsage: {$sumScript}"
            );
        }

        // Positive controls: legitimate attribute filters and object filters still work.
        $this->assertTrue($fm->run("record\\exists('Account', 'name', 'B1j Positive Account')"));
        $this->assertTrue($fm->run("\$f = object\\create(); \$f['type'] = 'equals'; \$f['attribute'] = 'name'; \$f['value'] = 'B1j Positive Account'; record\\exists('Account', \$f)"));
        $this->assertSame(
            $account->getId(),
            $fm->run("record\\findOne('Account', 'name', 'asc', 'name*', 'B1j Positive%')")
        );
    }

    public function testB1kEnvUserAttributeBlocksSystemRestrictedAndCredentialAttributes(): void
    {
        $em = $this->getEntityManager();
        $user = $this->createUser([
            'userName' => 'b1k_env_attr_user',
            'password' => 'SecretPass123!',
            'apiKey' => 'b1k-api-key-val',
            'secretKey' => 'b1k-secret-key-val',
        ]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(User::ENTITY_TYPE)
                ->set(['passwordVersion' => 7])
                ->where(['id' => $user->getId()])
                ->build()
        );

        $this->authenticate('b1k_env_attr_user', password: 'SecretPass123!');
        $fm = $this->getContainer()->getByClass(Manager::class);

        foreach ([
            'password',
            'Password',
            'passwordVersion',
            'password_version',
            'apiKey',
            'API_KEY',
            'secretKey',
            'SECRET_KEY',
            'token',
            'authTokenId',
            'authLogRecordId',
        ] as $attr) {
            $this->assertNull(
                $fm->run("env\\userAttribute('{$attr}')"),
                "B1k/QA-LOW-MED-5: env\\userAttribute('{$attr}') must return null."
            );
        }

        // Positive control: safe attributes remain readable.
        $this->assertSame('b1k_env_attr_user', $fm->run("env\\userAttribute('userName')"));
    }

    public function testB1lFormulaAllowsContactEmailPhoneOperationsWhileBlockingSuperAdminLinkedEmailPhone(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getContainer()->getByClass(Manager::class);

        $contact1 = $em->createEntity(Contact::ENTITY_TYPE, ['firstName' => 'B1l', 'lastName' => 'ContactOne']);
        $contact2 = $em->createEntity(Contact::ENTITY_TYPE, ['firstName' => 'B1l', 'lastName' => 'ContactTwo']);

        $contactEmail = $em->createEntity(\Espo\Entities\EmailAddress::ENTITY_TYPE, [
            'name' => 'b1l-contact-only@example.test',
        ]);
        $contactPhone = $em->createEntity(\Espo\Entities\PhoneNumber::ENTITY_TYPE, [
            'name' => '+15550107777',
        ]);
        $em->getRDBRepository(Contact::ENTITY_TYPE)->getRelation($contact1, 'emailAddresses')->relate($contactEmail);
        $em->getRDBRepository(Contact::ENTITY_TYPE)->getRelation($contact1, 'phoneNumbers')->relate($contactPhone);

        // 1. Legitimate CRM Formula operations on Contact-only EmailAddress / PhoneNumber MUST succeed (BC).
        $updateOk = false;
        try {
            $fm->run("record\\update('EmailAddress', '{$contactEmail->getId()}', 'optOut', true)");
            $updateOk = true;
        } catch (NotAllowedUsage) {
            $updateOk = false;
        }
        $this->assertTrue(
            $updateOk,
            'B1l/DEFECT-4: Formula record\\update on Contact-only EmailAddress (optOut) must remain allowed.'
        );
        $this->assertTrue(
            (bool) $em->getEntityById(\Espo\Entities\EmailAddress::ENTITY_TYPE, $contactEmail->getId())->get('optOut')
        );

        $relateOk = false;
        try {
            $fm->run("record\\relate('Contact', '{$contact2->getId()}', 'emailAddresses', '{$contactEmail->getId()}')");
            $fm->run("record\\unrelate('Contact', '{$contact2->getId()}', 'emailAddresses', '{$contactEmail->getId()}')");
            $fm->run("record\\updateRelationColumn('Contact', '{$contact1->getId()}', 'phoneNumbers', '{$contactPhone->getId()}', 'primary', true)");
            $relateOk = true;
        } catch (NotAllowedUsage) {
            $relateOk = false;
        }
        $this->assertTrue(
            $relateOk,
            'B1l/DEFECT-4: Formula record\\relate/unrelate/updateRelationColumn on Contact emailAddresses/phoneNumbers must remain allowed.'
        );

        // 2. EmailAddress / PhoneNumber linked to super-admin MUST still be strictly blocked (2FA hijack defense).
        $superAdmin = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'b1l_super_admin_2fa',
            'lastName' => 'SuperAdmin',
            'type' => User::TYPE_SUPER_ADMIN,
        ]);
        $saEmail = $em->createEntity(\Espo\Entities\EmailAddress::ENTITY_TYPE, [
            'name' => 'b1l-sa-2fa@example.test',
        ]);
        $saPhone = $em->createEntity(\Espo\Entities\PhoneNumber::ENTITY_TYPE, [
            'name' => '+15550108888',
        ]);
        $em->getRDBRepository(User::ENTITY_TYPE)->getRelation($superAdmin, 'emailAddresses')->relate($saEmail);
        $em->getRDBRepository(User::ENTITY_TYPE)->getRelation($superAdmin, 'phoneNumbers')->relate($saPhone);

        foreach ([
            "record\\update('EmailAddress', '{$saEmail->getId()}', 'name', 'hijack@evil.test')",
            "record\\delete('EmailAddress', '{$saEmail->getId()}')",
            "record\\update('PhoneNumber', '{$saPhone->getId()}', 'name', '+15559991111')",
            "record\\delete('PhoneNumber', '{$saPhone->getId()}')",
            "record\\relate('User', '{$superAdmin->getId()}', 'emailAddresses', '{$contactEmail->getId()}')",
            "record\\unrelate('User', '{$superAdmin->getId()}', 'emailAddresses', '{$saEmail->getId()}')",
            "record\\updateRelationColumn('User', '{$superAdmin->getId()}', 'emailAddresses', '{$saEmail->getId()}', 'primary', false)",
        ] as $script) {
            $blocked = false;
            try {
                $fm->run($script);
            } catch (NotAllowedUsage) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "B1l/DEFECT-4: Super-admin linked EmailAddress/PhoneNumber or User relation must be blocked: {$script}"
            );
        }
        $this->assertSame(
            'b1l-sa-2fa@example.test',
            $em->getEntityById(\Espo\Entities\EmailAddress::ENTITY_TYPE, $saEmail->getId())->get('name')
        );
    }

    public function testB1m2aFormulaBlocksForeignLinkStubHasOneLinkMultipleAndSendAccessInfoAndOrmDefsAcl(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getContainer()->getByClass(Manager::class);

        $superAdmin = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'b1m2a_super_admin',
            'lastName' => 'SuperAdmin',
            'type' => User::TYPE_SUPER_ADMIN,
            'emailAddress' => 'b1m2a-sa@example.test',
            'isActive' => true,
        ]);
        $regularUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'b1m2a_regular_user',
            'lastName' => 'Regular',
            'type' => User::TYPE_REGULAR,
            'isActive' => true,
        ]);

        // Seed OAuthClient + OAuthClientSecret (systemWriteForbidden).
        $victimClient = $em->createEntity('OAuthClient', [
            'name' => 'B1m2a Victim Client',
            'clientId' => 'b1m2a-victim-cid',
            'grantTypes' => ['client_credentials'],
            'isActive' => true,
        ]);
        $victimSecret = $em->createEntity('OAuthClientSecret', [
            'clientId' => $victimClient->getId(),
            'hash' => 'b1m2a-secret-hash',
            'isActive' => true,
        ]);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, ['firstName' => 'B1m2a', 'lastName' => 'Contact']);
        $saEmail = $em->getRDBRepository(\Espo\Entities\EmailAddress::ENTITY_TYPE)
            ->where(['lower' => 'b1m2a-sa@example.test'])
            ->findOne();
        $this->assertNotNull($saEmail);

        // 1. HIGH-2: isLinkStub / hasOne / linkMultiple mutations targeting systemWriteForbidden or super-admin must fail.
        foreach ([
            "record\\create('OAuthClient', 'name', 'Hijack', 'clientId', 'hijack-cid', 'secretsIds', list('{$victimSecret->getId()}'))",
            "record\\create('Contact', 'lastName', 'PortalHijack', 'portalUserId', '{$superAdmin->getId()}')",
            "record\\create('Team', 'name', 'TeamHijack', 'usersIds', list('{$superAdmin->getId()}'))",
            "record\\relate('Contact', '{$contact->getId()}', 'emailAddresses', '{$saEmail->getId()}')",
        ] as $script) {
            $blocked = false;
            try {
                $fm->run($script);
            } catch (NotAllowedUsage) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "B1m-2a/HIGH-2: Formula must block foreign linkStub/hasOne/EmailAddress mutation: {$script}"
            );
        }

        // EntityGroup\AddLinkMultipleIdType on Meeting targeting super-admin must be blocked.
        $meeting = $em->createEntity(\Espo\Modules\Crm\Entities\Meeting::ENTITY_TYPE, [
            'name' => 'B1m2a Meeting',
            'dateStart' => '2026-12-01 10:00:00',
            'dateEnd' => '2026-12-01 11:00:00',
        ]);
        $formulaService = $this->getInjectableFactory()->create(\Espo\Tools\Formula\Service::class);
        $meetingRes = $formulaService->run(
            "entity\\addLinkMultipleId('users', '{$superAdmin->getId()}');",
            \Espo\Core\Field\LinkParent::create(\Espo\Modules\Crm\Entities\Meeting::ENTITY_TYPE, $meeting->getId())
        );
        $this->assertFalse(
            $meetingRes->isSuccess(),
            'B1m-2a/HIGH-2: entity\\addLinkMultipleId(users, superAdmin) must be blocked.'
        );

        // Positive control: normal BELONGS_TO assignment (Account.assignedUserId = superAdmin) remains allowed.
        $accId = $fm->run("record\\create('Account', 'name', 'B1m2a Assigned OK', 'assignedUserId', '{$superAdmin->getId()}')");
        $this->assertIsString($accId);

        // Positive control: Meeting already having superAdmin can still add a regular user via addLinkMultipleId.
        $em->getRDBRepository(\Espo\Modules\Crm\Entities\Meeting::ENTITY_TYPE)
            ->getRelation($meeting, 'users')
            ->relate($superAdmin);
        $meetingResOk = $formulaService->run(
            "entity\\addLinkMultipleId('users', '{$regularUser->getId()}');",
            \Espo\Core\Field\LinkParent::create(\Espo\Modules\Crm\Entities\Meeting::ENTITY_TYPE, $meeting->getId())
        );
        $this->assertTrue(
            $meetingResOk->isSuccess(),
            'B1m-2a/HIGH-2 positive control: Adding regular user to Meeting already containing superAdmin must succeed.'
        );

        // 2. HIGH-3: ext\user\sendAccessInfo(superAdmin) must throw NotAllowedUsage and schedule 0 jobs;
        //    Password\Service::sendAccessInfoForNewUser(superAdmin) must throw Error.
        $sendInfoBlocked = false;
        try {
            $fm->run("ext\\user\\sendAccessInfo('{$superAdmin->getId()}')");
        } catch (NotAllowedUsage) {
            $sendInfoBlocked = true;
        }
        $this->assertTrue(
            $sendInfoBlocked,
            'B1m-2a/HIGH-3: ext\\user\\sendAccessInfo on super-admin must throw NotAllowedUsage.'
        );
        $this->assertSame(
            0,
            $em->getRDBRepository(\Espo\Entities\Job::ENTITY_TYPE)
                ->where(['targetId' => $superAdmin->getId()])
                ->count(),
            'B1m-2a/HIGH-3: Blocked ext\\user\\sendAccessInfo(superAdmin) must schedule 0 jobs.'
        );

        $pwdService = $this->getInjectableFactory()->create(\Espo\Tools\UserSecurity\Password\Service::class);
        $pwdBlocked = false;
        try {
            $pwdService->sendAccessInfoForNewUser($superAdmin);
        } catch (\Espo\Core\Exceptions\Error) {
            $pwdBlocked = true;
        }
        $this->assertTrue(
            $pwdBlocked,
            'B1m-2a/HIGH-3: Password\\Service::sendAccessInfoForNewUser() must reject super-admin.'
        );

        // 3. MED-4: GlobalRestriction ormDefs-only entityAcl attribute User.deleteId must not be readable via Formula.
        $deleteIdBlocked = false;
        try {
            $fm->run("record\\attribute('User', '{$superAdmin->getId()}', 'deleteId')");
        } catch (NotAllowedUsage) {
            $deleteIdBlocked = true;
        }
        $this->assertTrue(
            $deleteIdBlocked,
            'B1m-2a/MED-4: record\\attribute(User, id, deleteId) must throw NotAllowedUsage.'
        );

        // 4. QA 20:58 HIGH-2: Shadow-row creation on EmailAddress/PhoneNumber matching a super-admin's address/number
        //    must be blocked, while creating an unrelated CRM EmailAddress succeeds.
        $superAdmin->set('phoneNumber', '+1-555-880-9911');
        $em->saveEntity($superAdmin);

        foreach ([
            "record\\create('EmailAddress', 'name', 'b1m2a-sa@example.test', 'optOut', true)",
            "record\\create('PhoneNumber', 'name', '+15558809911', 'optOut', true)",
        ] as $shadowScript) {
            $shadowBlocked = false;
            try {
                $fm->run($shadowScript);
            } catch (NotAllowedUsage) {
                $shadowBlocked = true;
            }
            $this->assertTrue(
                $shadowBlocked,
                "B1m-2a/QA-HIGH-2: Formula must block shadow-row creation matching super-admin: {$shadowScript}"
            );
        }

        $normalEaId = $fm->run("record\\create('EmailAddress', 'name', 'b1m2a-normal-crm@example.test')");
        $this->assertIsString($normalEaId);

        // 5. QA 20:58 HIGH-3 & Pivot Column Injection: record\relate/unrelate/updateRelationColumn targeting
        //    a super-admin's EmailAddress or overwriting midKeys/conditions (entityType/entityId) must be blocked.
        $saEmailRow = $em->getRDBRepository(\Espo\Entities\EmailAddress::ENTITY_TYPE)
            ->where(['lower' => 'b1m2a-sa@example.test'])
            ->findOne();
        $this->assertNotNull($saEmailRow);

        $pivotContact = $em->createEntity(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, [
            'firstName' => 'Pivot',
            'lastName' => 'Probe',
        ]);
        $attackerEa = $em->createEntity(\Espo\Entities\EmailAddress::ENTITY_TYPE, [
            'name' => 'b1m2a-attacker@example.test',
        ]);
        $em->getRDBRepository(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE)
            ->getRelation($pivotContact, 'emailAddresses')
            ->relate($attackerEa);

        foreach ([
            "record\\relate('Contact', '{$pivotContact->getId()}', 'emailAddresses', '{$saEmailRow->getId()}')",
            "record\\unrelate('Contact', '{$pivotContact->getId()}', 'emailAddresses', '{$saEmailRow->getId()}')",
            "record\\updateRelationColumn('Contact', '{$pivotContact->getId()}', 'emailAddresses', '{$saEmailRow->getId()}', 'primary', true)",
            "record\\relate('Contact', '{$pivotContact->getId()}', 'emailAddresses', '{$attackerEa->getId()}', object\\set(object\\set(object\\create(), 'entityType', 'User'), 'entityId', '{$superAdmin->getId()}'))",
            "record\\updateRelationColumn('Contact', '{$pivotContact->getId()}', 'emailAddresses', '{$attackerEa->getId()}', 'entityType', 'User')",
            "record\\updateRelationColumn('Contact', '{$pivotContact->getId()}', 'emailAddresses', '{$attackerEa->getId()}', 'entityId', '{$superAdmin->getId()}')",
        ] as $pivotScript) {
            $pivotBlocked = false;
            try {
                $fm->run($pivotScript);
            } catch (NotAllowedUsage) {
                $pivotBlocked = true;
            }
            $this->assertTrue(
                $pivotBlocked,
                "B1m-2a/QA-HIGH-3+Pivot: Formula must block super-admin EmailAddress relation or pivot-key overwrite: {$pivotScript}"
            );
        }

        // Positive control: updating an allowed additionalColumn (Meeting.users.status) for a regular user succeeds.
        $this->assertTrue(
            (bool) $fm->run("record\\updateRelationColumn('Meeting', '{$meeting->getId()}', 'users', '{$regularUser->getId()}', 'status', 'Accepted')")
        );

        // 6. R1 BLOCKER-1: HAS_ONE & BELONGS_TO->HAS_ONE side effects in record\relate & record\unrelate
        //    must NOT mutate super-admin User.contactId even when $foreignId is nonexistent or a regular user.
        $saContact = $em->createEntity(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, [
            'firstName' => 'SA',
            'lastName' => 'Contact',
        ]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()
                ->update()
                ->in(User::ENTITY_TYPE)
                ->set(['contactId' => $saContact->getId()])
                ->where(['id' => $superAdmin->getId()])
                ->build()
        );

        foreach ([
            "record\\unrelate('Contact', '{$saContact->getId()}', 'portalUser', 'nonexistent-user-id')",
            "record\\unrelate('Contact', '{$saContact->getId()}', 'portalUser', '{$regularUser->getId()}')",
            "record\\relate('Contact', '{$saContact->getId()}', 'portalUser', '{$regularUser->getId()}')",
            "record\\relate('User', '{$regularUser->getId()}', 'contact', '{$saContact->getId()}')",
        ] as $hasOneScript) {
            $hasOneBlocked = false;
            try {
                $fm->run($hasOneScript);
            } catch (NotAllowedUsage) {
                $hasOneBlocked = true;
            }
            $this->assertTrue(
                $hasOneBlocked,
                "B1m-2a/R1-BLOCKER-1: HAS_ONE/BELONGS_TO->HAS_ONE relation mutation must NOT touch super-admin: {$hasOneScript}"
            );
        }
        $saAfterHasOne = $em->getEntityById(User::ENTITY_TYPE, $superAdmin->getId());
        $this->assertSame(
            $saContact->getId(),
            $saAfterHasOne->get('contactId'),
            'B1m-2a/R1-BLOCKER-1: super-admin contactId must remain intact.'
        );

        // 7. R1 BLOCKER-2: Leading whitespace before 'ERASED:' in PhoneNumber.name must NOT bypass shadow-row defense.
        $erasedWsBlocked = false;
        try {
            $fm->run("record\\create('PhoneNumber', 'name', ' ERASED:+1-555-880-9911', 'optOut', true, 'invalid', true)");
        } catch (NotAllowedUsage) {
            $erasedWsBlocked = true;
        }
        $this->assertTrue(
            $erasedWsBlocked,
            'B1m-2a/R1-BLOCKER-2: Leading-space ERASED: PhoneNumber shadow row matching super-admin digits must be blocked.'
        );

        // 8. R1 BLOCKER-3: CRM Contact emailAddress/phoneNumber & *Data fields must NOT create shadow rows or mutate
        //    super-admin EmailAddress/PhoneNumber rows via FieldProcessing\Saver.
        $saPhoneRow = $em->getRDBRepository(\Espo\Entities\PhoneNumber::ENTITY_TYPE)
            ->where(['numeric' => '15558809911'])
            ->findOne();
        $this->assertNotNull($saPhoneRow);

        foreach ([
            "record\\create('Contact', 'lastName', 'B3Phone', 'phoneNumber', '+15558809911', 'phoneNumberIsOptedOut', true, 'phoneNumberIsInvalid', true)",
            "record\\create('Contact', 'lastName', 'B3PhoneExact', 'phoneNumber', '+1-555-880-9911', 'phoneNumberIsOptedOut', true)",
            "record\\create('Contact', 'lastName', 'B3Email', 'emailAddress', 'b1m2a-sa@example.test', 'emailAddressIsOptedOut', true, 'emailAddressIsInvalid', true)",
            "record\\create('Contact', 'lastName', 'B3EmailData', 'emailAddressData', list(object\\set(object\\set(object\\create(), 'emailAddress', 'b1m2a-sa@example.test'), 'optOut', true)))",
            "record\\create('Contact', 'lastName', 'B3PhoneData', 'phoneNumberData', list(object\\set(object\\set(object\\create(), 'phoneNumber', '+15558809911'), 'optOut', true)))",
        ] as $saverBypassScript) {
            $saverBlocked = false;
            try {
                $fm->run($saverBypassScript);
            } catch (NotAllowedUsage) {
                $saverBlocked = true;
            }
            $this->assertTrue(
                $saverBlocked,
                "B1m-2a/R1-BLOCKER-3: CRM Contact email/phone field must NOT touch super-admin EmailAddress/PhoneNumber: {$saverBypassScript}"
            );
        }

        $saEmailReloaded = $em->getEntityById(\Espo\Entities\EmailAddress::ENTITY_TYPE, $saEmailRow->getId());
        $saPhoneReloaded = $em->getEntityById(\Espo\Entities\PhoneNumber::ENTITY_TYPE, $saPhoneRow->getId());
        $this->assertFalse((bool) $saEmailReloaded->get('optOut'));
        $this->assertFalse((bool) $saEmailReloaded->get('invalid'));
        $this->assertFalse((bool) $saPhoneReloaded->get('optOut'));
        $this->assertFalse((bool) $saPhoneReloaded->get('invalid'));

        // Positive control: normal CRM Contact with non-admin email & phone still creates cleanly via Formula.
        $normalContactId = $fm->run("record\\create('Contact', 'lastName', 'NormalCrm', 'emailAddress', 'b1m2a-customer-ok@example.test', 'phoneNumber', '+1-555-222-3333')");
        $this->assertIsString($normalContactId);
    }

    public function testB1m2a2SystemRestrictionEmailPhoneDataNullIntAndSaverParity(): void
    {
        $em = $this->getEntityManager();
        $fm = $this->getContainer()->getByClass(Manager::class);

        $superAdmin = $this->createUser([
            'userName' => 'b1m2a2_sa',
            'type' => User::TYPE_SUPER_ADMIN,
            'emailAddress' => 'b1m2a2-sa@example.test',
            'phoneNumberData' => [
                (object) [
                    'phoneNumber' => '+1-555-770-8811',
                    'type' => 'Office',
                    'primary' => true,
                    'optOut' => false,
                    'invalid' => false,
                ],
            ],
        ], []);

        // 1. R2 BLOCKER-1: *Data => null (or non-array) must NOT bypass primary emailAddress/phoneNumber checks.
        foreach ([
            "record\\create('Contact', 'lastName', 'NullPhone', 'phoneNumberData', null, 'phoneNumber', '+15557708811', 'phoneNumberIsOptedOut', true, 'phoneNumberIsInvalid', true)",
            "record\\create('Contact', 'lastName', 'NullPhoneExact', 'phoneNumberData', null, 'phoneNumber', '+1-555-770-8811', 'phoneNumberIsOptedOut', true)",
            "record\\create('Contact', 'lastName', 'NullEmail', 'emailAddressData', null, 'emailAddress', 'b1m2a2-sa@example.test', 'emailAddressIsOptedOut', true, 'emailAddressIsInvalid', true)",
            "record\\create('Contact', 'lastName', 'BadTypeEmail', 'emailAddressData', 'not-an-array', 'emailAddress', 'b1m2a2-sa@example.test', 'emailAddressIsOptedOut', true)",
        ] as $nullDataScript) {
            $blocked = false;
            try {
                $fm->run($nullDataScript);
            } catch (NotAllowedUsage) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "B1m-2a2/BLOCKER-1: *Data => null/non-array must NOT bypass SystemRestriction: {$nullDataScript}"
            );
        }

        // 2. R2 BLOCKER-2: Integer scalar phoneNumber inside phoneNumberData must NOT bypass SystemRestriction.
        $intBlocked = false;
        try {
            $fm->run(
                "record\\create('Contact', 'lastName', 'IntPhone', 'phoneNumberData', list(object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', 15557708811), 'optOut', true), 'invalid', true)))"
            );
        } catch (NotAllowedUsage) {
            $intBlocked = true;
        }
        $this->assertTrue(
            $intBlocked,
            'B1m-2a2/BLOCKER-2: Integer scalar phoneNumber in phoneNumberData must be coerced and blocked.'
        );

        // 3. R2 BLOCKER-3: Existing Contact sharing super-admin EmailAddress/PhoneNumber:
        //    unchanged *Data + *IsOptedOut/*IsInvalid overrides, defaultType override (Office -> Mobile), and $noPrimary promotion must be blocked.
        $sharedContact = $em->createEntity(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, [
            'firstName' => 'Shared',
            'lastName' => 'Contact',
            'emailAddress' => 'b1m2a2-sa@example.test',
            'phoneNumber' => '+1-555-770-8811',
        ]);

        foreach ([
            "record\\update('Contact', '{$sharedContact->getId()}', 'emailAddressData', list(object\\set(object\\set(object\\create(), 'emailAddress', 'b1m2a2-sa@example.test'), 'primary', true)), 'emailAddressIsOptedOut', true, 'emailAddressIsInvalid', true)",
            "record\\update('Contact', '{$sharedContact->getId()}', 'phoneNumberData', list(object\\set(object\\set(object\\create(), 'phoneNumber', '+1-555-770-8811'), 'primary', true)), 'phoneNumberIsOptedOut', true, 'phoneNumberIsInvalid', true)",
            "record\\update('Contact', '{$sharedContact->getId()}', 'phoneNumberData', list(object\\set(object\\set(object\\create(), 'phoneNumber', '+1-555-770-8811'), 'primary', true)))",
        ] as $overrideScript) {
            $overrideBlocked = false;
            try {
                $fm->run($overrideScript);
            } catch (NotAllowedUsage) {
                $overrideBlocked = true;
            }
            $this->assertTrue(
                $overrideBlocked,
                "B1m-2a2/BLOCKER-3: *Data with *IsOptedOut/*IsInvalid or defaultType override must be blocked: {$overrideScript}"
            );
        }

        // Verify super-admin rows remained untouched.
        $saEmail = $em->getRDBRepository(\Espo\Entities\EmailAddress::ENTITY_TYPE)
            ->where(['lower' => 'b1m2a2-sa@example.test'])
            ->findOne();
        $saPhone = $em->getRDBRepository(\Espo\Entities\PhoneNumber::ENTITY_TYPE)
            ->where(['numeric' => '15557708811'])
            ->findOne();
        $this->assertNotNull($saEmail);
        $this->assertNotNull($saPhone);
        $this->assertFalse((bool) $saEmail->get('optOut'));
        $this->assertFalse((bool) $saEmail->get('invalid'));
        $this->assertFalse((bool) $saPhone->get('optOut'));
        $this->assertFalse((bool) $saPhone->get('invalid'));
        $this->assertSame('Office', $saPhone->get('type'));

        // 4. R1 BLOCKER-1..4 + Notes:
        //    (a) BLOCKER-1: PhoneNumber.type empty string / int / false / non-scalar must NOT overwrite super-admin 'Mobile' type.
        //    (b) BLOCKER-2: Pure-digit phoneNumber key (PHP int array-key coercion) must NOT bypass *IsOptedOut/*IsInvalid override.
        //    (c) BLOCKER-3: Multiple primary: true entries in *Data must apply last-primary-wins and block demoting super-admin primary.
        //    (d) BLOCKER-4: SetAttributeType `name = 15557708822;` (int scalar) on PhoneNumber must NOT create shadow row.
        //    (e) True $noPrimary promotion & storePrimaryEmpty() secondary-link promotion must be blocked.
        $this->createUser([
            'userName' => 'b1m2a2_sa_digits',
            'type' => User::TYPE_SUPER_ADMIN,
            'phoneNumber' => '15557708822', // Default type = 'Mobile', pure-digit key
        ], []);

        $mobileSharedContact = $em->createEntity(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, [
            'firstName' => 'Mobile',
            'lastName' => 'Shared',
            'phoneNumberData' => [
                (object) ['phoneNumber' => '+1-555-000-0001', 'type' => 'Mobile', 'primary' => true],
                (object) ['phoneNumber' => '15557708822', 'type' => 'Mobile', 'primary' => false],
            ],
            'emailAddressData' => [
                (object) ['emailAddress' => 'b1m2a2-nonadmin-primary@example.test', 'primary' => true],
                (object) ['emailAddress' => 'b1m2a2-sa@example.test', 'primary' => false],
            ],
        ]);
        $primarySaDigitContact = $em->createEntity(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, [
            'firstName' => 'Primary',
            'lastName' => 'Digits',
            'phoneNumber' => '15557708822',
        ]);

        foreach ([
            // BLOCKER-1: type => '' / 123 / false / list() on 'Mobile' super-admin PhoneNumber
            "record\\update('Contact', '{$primarySaDigitContact->getId()}', 'phoneNumberData', list(object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '15557708822'), 'primary', true), 'type', '')))",
            "record\\update('Contact', '{$primarySaDigitContact->getId()}', 'phoneNumberData', list(object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '15557708822'), 'primary', true), 'type', 123)))",
            "record\\update('Contact', '{$primarySaDigitContact->getId()}', 'phoneNumberData', list(object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '15557708822'), 'primary', true), 'type', false)))",
            "record\\update('Contact', '{$primarySaDigitContact->getId()}', 'phoneNumberData', list(object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '15557708822'), 'primary', true), 'type', list())))",
            // BLOCKER-2: non-primary pure-digit phoneNumber + named phoneNumber override
            "record\\update('Contact', '{$mobileSharedContact->getId()}', 'phoneNumberData', list(object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '+1-555-000-0001'), 'primary', true), 'type', 'Mobile'), object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '15557708822'), 'primary', false), 'type', 'Mobile')), 'phoneNumber', '15557708822', 'phoneNumberIsOptedOut', true, 'phoneNumberIsInvalid', true)",
            // BLOCKER-3: multiple primary:true entries demoting super-admin primary email/phone
            "record\\update('Contact', '{$sharedContact->getId()}', 'emailAddressData', list(object\\set(object\\set(object\\create(), 'emailAddress', 'b1m2a2-sa@example.test'), 'primary', true), object\\set(object\\set(object\\create(), 'emailAddress', 'b1m2a2-attacker@example.test'), 'primary', true)))",
            "record\\update('Contact', '{$primarySaDigitContact->getId()}', 'phoneNumberData', list(object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '15557708822'), 'primary', true), 'type', 'Mobile'), object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '+1-555-000-0099'), 'primary', true), 'type', 'Mobile')))",
            // True $noPrimary promotion (secondary super-admin placed first with no primary flag)
            "record\\update('Contact', '{$mobileSharedContact->getId()}', 'emailAddressData', list(object\\set(object\\create(), 'emailAddress', 'b1m2a2-sa@example.test'), object\\set(object\\create(), 'emailAddress', 'b1m2a2-nonadmin-primary@example.test')))",
            "record\\update('Contact', '{$mobileSharedContact->getId()}', 'phoneNumberData', list(object\\set(object\\set(object\\create(), 'phoneNumber', '15557708822'), 'type', 'Mobile'), object\\set(object\\set(object\\create(), 'phoneNumber', '+1-555-000-0001'), 'type', 'Mobile')))",
            // storePrimaryEmpty() secondary-link promotion when clearing non-admin primary
            "record\\update('Contact', '{$mobileSharedContact->getId()}', 'emailAddress', null)",
            "record\\update('Contact', '{$mobileSharedContact->getId()}', 'phoneNumber', null)",
        ] as $r1Script) {
            $r1Blocked = false;
            try {
                $fm->run($r1Script);
            } catch (NotAllowedUsage) {
                $r1Blocked = true;
            }
            $this->assertTrue(
                $r1Blocked,
                "B1m-2a2/R1: Attack script must be blocked by SystemRestriction: {$r1Script}"
            );
        }

        // BLOCKER-4: SetAttributeType `name = 15557708822;` on PhoneNumber entity must be blocked.
        $otherPhone = $em->createEntity(\Espo\Entities\PhoneNumber::ENTITY_TYPE, [
            'name' => '+1-555-999-0000',
        ]);
        $intNameBlocked = false;
        try {
            $fm->run("name = 15557708822; optOut = true; invalid = true;", $otherPhone);
        } catch (NotAllowedUsage) {
            $intNameBlocked = true;
        }
        $this->assertTrue(
            $intNameBlocked,
            'B1m-2a2/R1-BLOCKER-4: Integer scalar `name = 15557708822;` on PhoneNumber must be blocked.'
        );

        $saDigitPhone = $em->getRDBRepository(\Espo\Entities\PhoneNumber::ENTITY_TYPE)
            ->where(['numeric' => '15557708822'])
            ->findOne();
        $this->assertNotNull($saDigitPhone);
        $this->assertSame('Mobile', $saDigitPhone->get('type'));
        $this->assertFalse((bool) $saDigitPhone->get('optOut'));
        $this->assertFalse((bool) $saDigitPhone->get('invalid'));

        // 5. R2 BLOCKER-1 & BLOCKER-2:
        //    (a) BLOCKER-1: Duplicate key in *Data (`[attacker(primary=false), superAdmin(primary=true), attacker(primary=true)]`)
        //        must track $keyList input order instead of PHP associative array first-seen order.
        //    (b) BLOCKER-2: `'0'` / `' 0 '` entries (skipped by Saver's empty($key)) must NOT act as dummy last-primary
        //        masking promotion of a secondary super-admin email/phone.
        foreach ([
            // R2 BLOCKER-1 (Email): duplicate attacker key re-promoted last demotes super-admin primary.
            "record\\update('Contact', '{$sharedContact->getId()}', 'emailAddressData', list(object\\set(object\\set(object\\create(), 'emailAddress', 'b1m2a2-dup-att@example.test'), 'primary', false), object\\set(object\\set(object\\create(), 'emailAddress', 'b1m2a2-sa@example.test'), 'primary', true), object\\set(object\\set(object\\create(), 'emailAddress', 'b1m2a2-dup-att@example.test'), 'primary', true)))",
            // R2 BLOCKER-1 (Phone): duplicate attacker key re-promoted last demotes pure-digit super-admin primary.
            "record\\update('Contact', '{$primarySaDigitContact->getId()}', 'phoneNumberData', list(object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '+1-555-000-0088'), 'primary', false), 'type', 'Mobile'), object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '15557708822'), 'primary', true), 'type', 'Mobile'), object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '+1-555-000-0088'), 'primary', true), 'type', 'Mobile')))",
            // R2 BLOCKER-2 (Email): trailing ' 0 ' (primary=true) is skipped by Saver, so super-admin secondary gets promoted!
            "record\\update('Contact', '{$mobileSharedContact->getId()}', 'emailAddressData', list(object\\set(object\\set(object\\create(), 'emailAddress', 'b1m2a2-nonadmin-primary@example.test'), 'primary', false), object\\set(object\\set(object\\create(), 'emailAddress', 'b1m2a2-sa@example.test'), 'primary', true), object\\set(object\\set(object\\create(), 'emailAddress', ' 0 '), 'primary', true)))",
            // R2 BLOCKER-2 (Phone): trailing '0' (primary=true) is skipped by Saver, so super-admin secondary gets promoted!
            "record\\update('Contact', '{$mobileSharedContact->getId()}', 'phoneNumberData', list(object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '+1-555-000-0001'), 'primary', false), 'type', 'Mobile'), object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '15557708822'), 'primary', true), 'type', 'Mobile'), object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '0'), 'primary', true), 'type', 'Mobile')))",
        ] as $r2Script) {
            $r2Blocked = false;
            try {
                $fm->run($r2Script);
            } catch (NotAllowedUsage) {
                $r2Blocked = true;
            }
            $this->assertTrue(
                $r2Blocked,
                "B1m-2a2/R2: Duplicate-key or '0'-skip attack must be blocked by SystemRestriction: {$r2Script}"
            );
        }

        // Case-insensitive/underscore checkAttributeWrite parity with checkAttributeRead.
        $sr = $this->getInjectableFactory()->create(\Espo\Core\Acl\SystemRestriction::class);
        $this->assertFalse($sr->checkAttributeWrite(User::ENTITY_TYPE, 'DELETE_ID'));
        $this->assertFalse($sr->checkAttributeWrite(User::ENTITY_TYPE, 'deleteId'));

        // Positive controls:
        // (a) Updating an unrelated field on $sharedContact still succeeds.
        $fm->run("record\\update('Contact', '{$sharedContact->getId()}', 'description', 'Unrelated update OK')");
        $this->assertSame(
            'Unrelated update OK',
            $em->getEntityById(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, $sharedContact->getId())->get('description')
        );
        // (b) Adding a non-admin secondary email/phone on $sharedContact while keeping super-admin primary intact succeeds (BC).
        $fm->run(
            "record\\update('Contact', '{$sharedContact->getId()}', " .
            "'emailAddressData', list(object\\set(object\\set(object\\create(), 'emailAddress', 'b1m2a2-sa@example.test'), 'primary', true), object\\set(object\\set(object\\create(), 'emailAddress', 'b1m2a2-extra-nonadmin@example.test'), 'primary', false)), " .
            "'phoneNumberData', list(object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '+1-555-770-8811'), 'primary', true), 'type', 'Office'), object\\set(object\\set(object\\set(object\\create(), 'phoneNumber', '+1-555-770-9999'), 'primary', false), 'type', 'Mobile')))"
        );
        $reloadedShared = $em->getEntityById(\Espo\Modules\Crm\Entities\Contact::ENTITY_TYPE, $sharedContact->getId());
        $this->assertSame('b1m2a2-sa@example.test', $reloadedShared->get('emailAddress'));
        $this->assertSame('+1-555-770-8811', $reloadedShared->get('phoneNumber'));
        // (c) Creating a normal Contact with emailAddressData => null and non-admin email still succeeds.
        $okId = $fm->run("record\\create('Contact', 'lastName', 'NormalNullData', 'emailAddressData', null, 'emailAddress', 'b1m2a2-normal@example.test')");
        $this->assertIsString($okId);
    }
}
