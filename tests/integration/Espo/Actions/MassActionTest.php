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

namespace tests\integration\Espo\Actions;

use Espo\Core\MassAction\Api\PostProcess;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;

use Espo\Core\MassAction\ServiceParams;
use Espo\Core\MassAction\Service;
use Espo\Core\MassAction\Params as MassActionParams;
use Espo\Core\MassAction\Jobs\Process as JobProcess;
use Espo\Core\Job\Job\Data as JobData;

use Espo\Core\Select\SearchParams;

use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Webhook\Manager as WebhookManager;
use Espo\Entities\ActionHistoryRecord;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAccount;
use Espo\Entities\EmailFolder;
use Espo\Entities\MassAction as MassActionEntity;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\Webhook;
use Espo\Entities\WebhookEventQueueItem;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\DocumentFolder;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\EntityManager;
use Espo\Tools\MassUpdate\Data as MassUpdateData;
use Espo\Tools\MassUpdate\Processor;
use PDO;
use PDOException;
use RuntimeException;
use tests\integration\Core\BaseTestCase;

class MassActionTest extends BaseTestCase
{
    /** @var EntityManager */
    private $entityManager;

    private ?PostProcess $action = null;

    private function init(): void
    {
        $this->entityManager = $this->getApplication()
            ->getContainer()
            ->getByClass(EntityManager::class);

        $this->action = $this->getInjectableFactory()->create(PostProcess::class);
    }

    private function getAdminUser(): User
    {
        $repository = $this->getContainer()
            ->getByClass(EntityManager::class)
            ->getRDBRepositoryByClass(User::class);

        $user = $repository
            ->where(['type' => User::TYPE_ADMIN])
            ->findOne();

        if (!$user) {
            $user = $repository->getNew();
            $user->set('userName', 'test-admin');
            $user->set('type', User::TYPE_ADMIN);

            $repository->save($user);
        }

        return $user;
    }

    public function testUpdate1(): void
    {
        $adminUser = $this->getAdminUser();

        $this->createUser([
            'userName' => 'admin-test',
            'type' => 'admin',
        ]);

        $this->authenticate('admin-test');
        $this->init();

        $account = $this->entityManager->createEntity('Account', [
            'name' => 'test',
        ]);

        $data = [
            'entityType' => 'Account',
            'action' => 'update',
            'params' => [
                'ids' => [$account->getId()],
            ],
            'data' => [
                'assignedUserId' => $adminUser->getId(),
            ],
        ];

        $request = $this->createRequest(
            'POST',
            [],
            ['Content-Type' => 'application/json'],
            json_encode($data)
        );

        $this->action->process($request);

        $accountReloaded = $this->entityManager->getEntityById('Account', $account->getId());

        $this->assertEquals($adminUser->getId(), $accountReloaded->get('assignedUserId'));
    }

    public function testUpdateNotAllowed(): void
    {
        $this->init();

        $data = [
            'entityType' => 'Role',
            'action' => 'update',
            'params' => [
                'ids' => ['arbitrary-id'],
            ],
            'data' => [
                'name' => '1'
            ],
        ];

        $request = $this->createRequest(
            'POST',
            [],
            ['Content-Type' => 'application/json'],
            json_encode($data)
        );

        $this->createMock(ResponseWrapper::class);

        $this->expectException(Forbidden::class);

        $this->action->process($request);
    }

    public function testAcl1(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser('tester', [
            'massUpdatePermission' => 'yes',
            'data' => [
                'Account' => [
                    'create' => 'no',
                    'read' => 'all',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
            ],
        ]);

        $account1 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => '1',
            'assignedUserId' => $user->getId(),
        ]);

        $account2 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => '2',
        ]);

        $this->authenticate('tester');

        $injectableFactory = $this->getInjectableFactory();

        $this->assertEquals($user->getId(), $this->getContainer()->getByClass(User::class)->getId());

        /** @var Service $service */
        $service = $injectableFactory->create(Service::class);

        $serviceParams = ServiceParams
            ::create(
                MassActionParams::createWithSearchParams('Account', SearchParams::create())
            )
            ->withIsIdle();

        $serviceResult = $service->process(
            'Account',
            'update',
            $serviceParams,
            (object) [
                'type' => 'Customer',
            ]
        );

        $this->assertFalse($serviceResult->hasResult());

        $massActionId = $serviceResult->getId();

        $this->authenticate(null);

        $this->assertEquals('system', $this->getContainer()->getByClass(User::class)->getId());

        $injectableFactory1 = $this->getInjectableFactory();

        $process = $injectableFactory1->create(JobProcess::class);

        $process->run(JobData::create()->withTargetId($massActionId));

        $em->refreshEntity($account1);
        $em->refreshEntity($account2);

        $this->assertEquals('Customer', $account1->get('type'));
        $this->assertEquals(null, $account2->get('type'));
    }

    public function testAcl2()
    {
        $user = $this->createUser('tester', [
            'massUpdatePermission' => 'yes',
            'data' => [
                'User' => [
                    'create' => 'no',
                    'read' => 'all',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
            ],
        ]);

        $this->createUser('tester-1', []);

        $this->authenticate('tester');

        $injectableFactory = $this->getInjectableFactory();

        $this->assertEquals($user->getId(), $this->getContainer()->getByClass(User::class)->getId());

        $service = $injectableFactory->create(Service::class);

        $serviceParams = ServiceParams
            ::create(
                MassActionParams::createWithSearchParams('User', SearchParams::create())
            )
            ->withIsIdle();

        $serviceResult = $service->process(
            'User',
            'update',
            $serviceParams,
            (object) [
                'title' => 'Tester',
            ]
        );

        $this->assertFalse($serviceResult->hasResult());

        $massActionId = $serviceResult->getId();

        $this->authenticate(null);

        $this->assertEquals('system', $this->getContainer()->getByClass(User::class)->getId());

        $injectableFactory1 = $this->getInjectableFactory();

        $process = $injectableFactory1->create(JobProcess::class);

        // Mass-update for User entity type is allowed only for admins.
        $this->expectException(RuntimeException::class);

        $process->run(JobData::create()->withTargetId($massActionId));
    }

    public function testMassUpdateLinkAccess(): void
    {
        $user = $this->createUser('tester', [
            'massUpdatePermission' => 'yes',
            'data' => [
                'Contact' => [
                    'create' => 'no',
                    'read' => 'own',
                    'edit' => 'no',
                    'delete' => 'no'
                ],
                'Opportunity' => [
                    'create' => 'yes',
                    'read' => 'team',
                    'edit' => 'own',
                    'delete' => 'own'
                ],
            ],
        ]);


        $this->authenticate('tester');

        $contact1 = $this->getEntityManager()
            ->createEntity(Contact::ENTITY_TYPE, [
                'lastName' => 'Contact 1',
                'assignedUserId' => $user->getId(),
            ]);

        $contact2 = $this->getEntityManager()
            ->createEntity(Contact::ENTITY_TYPE, [
                'lastName' => 'Contact 2',
            ]);

        $opp1 = $this->getEntityManager()
            ->createEntity(Opportunity::ENTITY_TYPE, [
                'name' => 'Opp 1',
                'assignedUserId' => $user->getId(),
            ]);

        $opp2 = $this->getEntityManager()
            ->createEntity(Opportunity::ENTITY_TYPE, [
                'name' => 'Opp 2',
                'assignedUserId' => $user->getId(),
            ]);

        $processor = $this->getInjectableFactory()->create(Processor::class);

        $params = MassActionParams::createWithIds(Opportunity::ENTITY_TYPE, [$opp1->getId(), $opp2->getId()]);

        $data = MassUpdateData::create()
            ->with('contactsIds', [$contact1->getId()]);
        $result = $processor->process($params, $data);
        $this->assertEquals(2, $result->getCount());

        $data = MassUpdateData::create()
            ->with('contactsIds', [$contact2->getId()]);
        $result = $processor->process($params, $data);
        $this->assertEquals(0, $result->getCount());
    }

    public function testIdleMassActionRejectsDisabledActionAtScheduleAndJobExecution(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser('idle_attacker', [
            'massUpdatePermission' => 'yes',
            'data' => [
                'Account' => [
                    'create' => 'yes',
                    'read' => 'all',
                    'edit' => 'all',
                    'delete' => 'no',
                ],
            ],
        ]);

        $attachment = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'createdById' => $user->getId(),
        ]);

        // 1. Scheduling idle disabled mass action ('update' on Attachment) must be rejected synchronously.
        $this->authenticate('idle_attacker');

        $service = $this->getInjectableFactory()->create(Service::class);
        $threwSync = false;
        try {
            $service->process(
                Attachment::ENTITY_TYPE,
                'update',
                ServiceParams::create(MassActionParams::createWithIds(Attachment::ENTITY_TYPE, [$attachment->getId()]))
                    ->withIsIdle(),
                (object) ['role' => Attachment::ROLE_EXPORT_FILE]
            );
        } catch (Forbidden) {
            $threwSync = true;
        }
        $this->assertTrue($threwSync, 'Scheduling idle MassUpdate on disabled scope Attachment must throw Forbidden.');

        // 2. Even if a stale/crafted MassAction record exists in DB, JobProcess::run() must refuse it via createForUser().
        $this->authenticate(null);

        $craftedParams = MassActionParams::createWithIds(Attachment::ENTITY_TYPE, [$attachment->getId()]);
        $massActionEntity = $em->createEntity(MassActionEntity::ENTITY_TYPE, [
            'entityType' => Attachment::ENTITY_TYPE,
            'action' => 'update',
            'params' => base64_encode(serialize($craftedParams)),
            'data' => (object) ['role' => Attachment::ROLE_EXPORT_FILE],
            'status' => MassActionEntity::STATUS_PENDING,
            'createdById' => $user->getId(),
        ]);

        $process = $this->getInjectableFactory()->create(JobProcess::class);
        $threwJob = false;
        try {
            $process->run(JobData::create()->withTargetId($massActionEntity->getId()));
        } catch (RuntimeException) {
            $threwJob = true;
        }
        $this->assertTrue($threwJob, 'JobProcess::run() must refuse disabled mass action via MassActionFactory::createForUser().');

        $em->refreshEntity($massActionEntity);
        $em->refreshEntity($attachment);
        $this->assertSame(MassActionEntity::STATUS_FAILED, $massActionEntity->getStatus());
        $this->assertSame(Attachment::ROLE_ATTACHMENT, $attachment->getRole());
    }

    public function testIdleMassActionRejectsDeactivatedUserAndLogsInitiatingUser(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser('idle_worker_user', [
            'massUpdatePermission' => 'yes',
            'data' => [
                'Account' => [
                    'create' => 'yes',
                    'read' => 'all',
                    'edit' => 'all',
                    'delete' => 'no',
                ],
            ],
        ]);

        $account1 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Idle Account 1']);
        $account2 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Idle Account 2']);

        $this->authenticate('idle_worker_user');

        $service = $this->getInjectableFactory()->create(Service::class);
        $res1 = $service->process(
            Account::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(Account::ENTITY_TYPE, [$account1->getId()]))
                ->withIsIdle(),
            (object) ['type' => 'Customer']
        );
        $res2 = $service->process(
            Account::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(Account::ENTITY_TYPE, [$account2->getId()]))
                ->withIsIdle(),
            (object) ['type' => 'Partner']
        );

        // Run first job while user is active -> ActionHistoryRecord must attribute userId to the initiating user, not 'system'.
        $this->authenticate(null);
        $this->getInjectableFactory()->create(JobProcess::class)
            ->run(JobData::create()->withTargetId($res1->getId()));

        $em->refreshEntity($account1);
        $this->assertSame('Customer', $account1->get('type'));

        $historyRecord = $em->getRDBRepositoryByClass(ActionHistoryRecord::class)
            ->where([
                'targetType' => Account::ENTITY_TYPE,
                'targetId' => $account1->getId(),
                'action' => 'update',
            ])
            ->findOne();
        $this->assertNotNull($historyRecord);
        $this->assertSame($user->getId(), $historyRecord->get('userId'));

        // Now deactivate user BEFORE second idle job runs -> must fail, mark MassAction Failed, and leave Account 2 untouched.
        $userReloaded = $em->getRDBRepositoryByClass(User::class)->getById($user->getId());
        $this->assertNotNull($userReloaded);
        $userReloaded->set('isActive', false);
        $em->saveEntity($userReloaded);

        $threwInactive = false;
        try {
            $this->getInjectableFactory()->create(JobProcess::class)
                ->run(JobData::create()->withTargetId($res2->getId()));
        } catch (RuntimeException) {
            $threwInactive = true;
        }
        $this->assertTrue($threwInactive, 'Idle MassAction job must refuse execution for a deactivated user.');

        $massAction2 = $em->getRDBRepositoryByClass(MassActionEntity::class)->getById($res2->getId());
        $this->assertNotNull($massAction2);
        $this->assertSame(MassActionEntity::STATUS_FAILED, $massAction2->getStatus());

        $em->refreshEntity($account2);
        $this->assertNull($account2->get('type'));
    }

    public function testMassDeleteEnforcesRecordTreeRoleAndWebhookHooks(): void
    {
        $em = $this->getEntityManager();

        $parent = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'Parent Folder']);
        $child = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'Child Folder',
            'parentId' => $parent->getId(),
        ]);
        $emptyLeaf = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'Empty Leaf']);

        $assignedRole = $em->createEntity(Role::ENTITY_TYPE, ['name' => 'In-Use Role']);
        $this->createUser([
            'userName' => 'role_holder',
            'rolesIds' => [$assignedRole->getId()],
        ]);

        $this->createUser(['userName' => 'mass_del_admin', 'type' => User::TYPE_ADMIN]);
        $this->authenticate('mass_del_admin');

        $service = $this->getInjectableFactory()->create(Service::class);

        // 1. MassDelete on Parent (has child) + EmptyLeaf -> Parent must be blocked, EmptyLeaf deleted.
        $folderResult = $service->process(
            DocumentFolder::ENTITY_TYPE,
            'delete',
            ServiceParams::create(
                MassActionParams::createWithIds(DocumentFolder::ENTITY_TYPE, [$parent->getId(), $emptyLeaf->getId()])
            ),
            (object) []
        );
        $this->assertSame(1, $folderResult->getResult()->getCount());
        $this->assertSame([$emptyLeaf->getId()], $folderResult->getResult()->getIds());
        $this->assertNotNull($em->getEntityById(DocumentFolder::ENTITY_TYPE, $parent->getId()));
        $this->assertNotNull($em->getEntityById(DocumentFolder::ENTITY_TYPE, $child->getId()));
        $this->assertNull($em->getEntityById(DocumentFolder::ENTITY_TYPE, $emptyLeaf->getId()));

        // 2. MassDelete on in-use Role must be blocked by Role\BeforeDelete hook.
        $roleResult = $service->process(
            Role::ENTITY_TYPE,
            'delete',
            ServiceParams::create(MassActionParams::createWithIds(Role::ENTITY_TYPE, [$assignedRole->getId()])),
            (object) []
        );
        $this->assertSame(0, $roleResult->getResult()->getCount());
        $this->assertNotNull($em->getEntityById(Role::ENTITY_TYPE, $assignedRole->getId()));

        // 3. MassDelete on Webhook must execute Webhook\AfterDelete to clear cached event.
        $webhook = $em->createEntity(Webhook::ENTITY_TYPE, [
            'event' => 'Account.create',
            'url' => 'https://example.invalid/hook',
            'isActive' => true,
        ]);
        $webhookManager = $this->getInjectableFactory()->create(WebhookManager::class);
        $webhookManager->addEvent('Account.create');

        $webhookResult = $service->process(
            Webhook::ENTITY_TYPE,
            'delete',
            ServiceParams::create(MassActionParams::createWithIds(Webhook::ENTITY_TYPE, [$webhook->getId()])),
            (object) []
        );
        $this->assertSame(1, $webhookResult->getResult()->getCount());
        $this->assertNull($em->getEntityById(Webhook::ENTITY_TYPE, $webhook->getId()));

        $accountAfter = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'After Webhook MassDelete']);
        $queuedCount = $em->getRDBRepositoryByClass(WebhookEventQueueItem::class)
            ->where(['targetId' => $accountAfter->getId()])
            ->count();
        $this->assertSame(0, $queuedCount, 'MassDelete on Webhook must clear webhook event cache via AfterDelete hook.');
    }

    public function testMassUpdateEnforcesRecordTreeCyclesEmailAccountAclAndUserEmailAddressDataBlocklist(): void
    {
        $em = $this->getEntityManager();

        // Setup users BEFORE authenticate()
        $user1 = $this->createUser('ea_user_1', [
            'massUpdatePermission' => 'yes',
            'data' => [
                'EmailAccountScope' => true,
                EmailAccount::ENTITY_TYPE => ['create' => 'yes', 'read' => 'own', 'edit' => 'own', 'delete' => 'own'],
                EmailFolder::ENTITY_TYPE => ['create' => 'yes', 'read' => 'own', 'edit' => 'own', 'delete' => 'own'],
            ],
        ]);
        $user2 = $this->createUser('ea_user_2', [
            'data' => [
                EmailFolder::ENTITY_TYPE => ['create' => 'yes', 'read' => 'own', 'edit' => 'own', 'delete' => 'own'],
            ],
        ]);
        $targetUser = $this->createUser('mass_target_user', []);
        $this->createUser(['userName' => 'mass_upd_admin', 'type' => User::TYPE_ADMIN]);

        $emailAccount1 = $em->createEntity(EmailAccount::ENTITY_TYPE, [
            'name' => 'User1 Mail',
            'assignedUserId' => $user1->getId(),
            'status' => 'Inactive',
        ]);
        $privateFolder2 = $em->createEntity(EmailFolder::ENTITY_TYPE, [
            'name' => 'User2 Private Folder',
            'assignedUserId' => $user2->getId(),
        ]);

        // 1. Cross-user EmailAccount.folderMap ACL bypass via MassUpdate must be blocked.
        $this->authenticate('ea_user_1');
        $user1Service = $this->getInjectableFactory()->create(Service::class);
        $eaRes = $user1Service->process(
            EmailAccount::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(EmailAccount::ENTITY_TYPE, [$emailAccount1->getId()])),
            (object) [
                'folderMap' => (object) ['INBOX' => $privateFolder2->getId()],
            ]
        );
        $this->assertSame(0, $eaRes->getResult()->getCount());
        $em->refreshEntity($emailAccount1);
        $this->assertNull($emailAccount1->get('folderMap'));

        // 2. DocumentFolder self-loop & ancestor cycle via MassUpdate must be blocked.
        $this->authenticate('mass_upd_admin');
        $adminService = $this->getInjectableFactory()->create(Service::class);

        $folderA = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'Folder A']);
        $folderB = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'Folder B',
            'parentId' => $folderA->getId(),
        ]);

        $selfLoopRes = $adminService->process(
            DocumentFolder::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(DocumentFolder::ENTITY_TYPE, [$folderA->getId()])),
            (object) ['parentId' => $folderA->getId()]
        );
        $this->assertSame(0, $selfLoopRes->getResult()->getCount());
        $em->refreshEntity($folderA);
        $this->assertNull($folderA->get('parentId'));

        $cycleRes = $adminService->process(
            DocumentFolder::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(DocumentFolder::ENTITY_TYPE, [$folderA->getId()])),
            (object) ['parentId' => $folderB->getId()]
        );
        $this->assertSame(0, $cycleRes->getResult()->getCount());
        $em->refreshEntity($folderA);
        $this->assertNull($folderA->get('parentId'));

        // 3. User MassUpdate must reject emailAddressData, email flags, authMethod, and passwordConfirm.
        foreach ([
            'emailAddressData' => [
                (object) ['emailAddress' => 'hijacked@example.invalid', 'primary' => true],
            ],
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
            'authMethod' => 'Hmac',
            'passwordConfirm' => 'secret123',
        ] as $attr => $val) {
            $threwForbidden = false;
            try {
                $adminService->process(
                    User::ENTITY_TYPE,
                    'update',
                    ServiceParams::create(MassActionParams::createWithIds(User::ENTITY_TYPE, [$targetUser->getId()])),
                    (object) [$attr => $val]
                );
            } catch (Forbidden) {
                $threwForbidden = true;
            }
            $this->assertTrue($threwForbidden, "User MassUpdate must block '$attr' attribute.");
        }
    }

    public function testMassUpdateEmailDoesNotMarkUnreadAsRead(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser('email_mass_user', [
            'massUpdatePermission' => 'yes',
            'data' => [
                Email::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'all', 'delete' => 'all'],
                Account::ENTITY_TYPE => ['read' => 'all'],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Mass Email Parent']);
        $email = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Unread Subject',
            'status' => Email::STATUS_ARCHIVED,
            'usersIds' => [$user->getId()],
        ]);

        $em->getRDBRepository(Email::ENTITY_TYPE)
            ->getRelation($email, 'users')
            ->updateColumns($user, ['isRead' => false]);

        $this->authenticate('email_mass_user');
        $service = $this->getInjectableFactory()->create(Service::class);

        $res = $service->process(
            Email::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(Email::ENTITY_TYPE, [$email->getId()])),
            (object) [
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => $account->getId(),
            ]
        );

        $this->assertSame(1, $res->getResult()->getCount());

        $isRead = $em->getRDBRepository(Email::ENTITY_TYPE)
            ->getRelation($email, 'users')
            ->getColumn($user, 'isRead');

        $this->assertFalse((bool) $isRead, 'MassUpdate on unread Email must NOT mark it as read.');
    }

    public function testCategoryTreeDirectRemovalCleansTransitiveClosure(): void
    {
        $em = $this->getEntityManager();

        $folderA = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'Tree A']);
        $folderB = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'Tree B',
            'parentId' => $folderA->getId(),
        ]);
        $folderC = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'Tree C',
            'parentId' => $folderB->getId(),
        ]);

        $pathRepo = $em->getRDBRepository('DocumentFolderPath');

        // Sanity: (A, C) transitive path exists before removal of B.
        $this->assertSame(
            1,
            $pathRepo->where(['ascendorId' => $folderA->getId(), 'descendorId' => $folderC->getId()])->count()
        );

        // Directly remove middle node B via ORM.
        $em->removeEntity($folderB);

        // (A, C) transitive path and all paths touching B must be removed.
        $this->assertSame(
            0,
            $pathRepo->where(['ascendorId' => $folderA->getId(), 'descendorId' => $folderC->getId()])->count(),
            'Removing middle node B must delete transitive (A, C) closure entry.'
        );
        $this->assertSame(
            0,
            $pathRepo->where([
                'OR' => [
                    'ascendorId' => $folderB->getId(),
                    'descendorId' => $folderB->getId(),
                ],
            ])->count()
        );

        // Self-paths (A, A) and (C, C) must remain intact.
        $this->assertSame(
            1,
            $pathRepo->where(['ascendorId' => $folderA->getId(), 'descendorId' => $folderA->getId()])->count()
        );
        $this->assertSame(
            1,
            $pathRepo->where(['ascendorId' => $folderC->getId(), 'descendorId' => $folderC->getId()])->count()
        );
    }

    public function testIdleMassUpdateFormulaUsesInitiatingUserAndJobRejectsNonPendingStatus(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('formula_mass_user', [
            'massUpdatePermission' => 'yes',
            'data' => [
                Account::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'all', 'delete' => 'all'],
            ],
        ]);
        $this->createUser(['userName' => 'formula_mass_admin', 'type' => User::TYPE_ADMIN]);

        $accountForRegular = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Formula Guard Regular']);
        $accountForAdmin = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Formula Guard Admin']);

        // Configure beforeSaveApiScript allowing only 'admin' or 'system' via env\userAttribute('type').
        // If 'system' leaks into the formula during idle MassUpdate, regular user's update would falsely succeed.
        $metadata = $this->getContainer()->get('metadata');
        $metadata->set('formula', Account::ENTITY_TYPE, [
            'beforeSaveApiScript' =>
                "ifThen(env\\userAttribute('type') != 'admin' && env\\userAttribute('type') != 'system', " .
                "recordService\\throwForbidden('Admin only'));",
        ]);
        $metadata->save();

        $this->getContainer()->get('dataManager')->clearCache();
        $this->getContainer()->get('dataManager')->rebuildMetadata();
        $this->reCreateApplication(reuse: false);

        // 1. Enqueue idle MassUpdate as regular user.
        $this->authenticate('formula_mass_user');
        $regularService = $this->getInjectableFactory()->create(Service::class);
        $regularIdle = $regularService->process(
            Account::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(Account::ENTITY_TYPE, [$accountForRegular->getId()]))
                ->withIsIdle(true),
            (object) ['type' => 'Customer']
        );
        $regularMassActionId = $regularIdle->getId();
        $this->assertNotNull($regularMassActionId);

        // 2. Enqueue idle MassUpdate as admin user (positive control proving the formula allows admins).
        $this->authenticate('formula_mass_admin');
        $adminService = $this->getInjectableFactory()->create(Service::class);
        $adminIdle = $adminService->process(
            Account::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(Account::ENTITY_TYPE, [$accountForAdmin->getId()]))
                ->withIsIdle(true),
            (object) ['type' => 'Partner']
        );
        $adminMassActionId = $adminIdle->getId();
        $this->assertNotNull($adminMassActionId);

        // 3. Switch container user to genuine 'system' user (simulating background cron worker).
        $this->authenticate(null);
        $this->assertSame('system', $this->getContainer()->getByClass(User::class)->getId());

        $job = $this->getInjectableFactory()->create(JobProcess::class);
        $job->run(JobData::create()->withTargetId($regularMassActionId));
        $job->run(JobData::create()->withTargetId($adminMassActionId));

        $em = $this->getEntityManager();
        $regularMassAction = $em->getRDBRepositoryByClass(MassActionEntity::class)->getById($regularMassActionId);
        $this->assertNotNull($regularMassAction);
        $this->assertSame(MassActionEntity::STATUS_SUCCESS, $regularMassAction->getStatus());
        $this->assertSame(
            0,
            $regularMassAction->getProcessedCount(),
            'beforeSaveApiScript env\\userAttribute(type) must see initiating regular user, not system.'
        );

        $accountRegularReloaded = $em->getEntityById(Account::ENTITY_TYPE, $accountForRegular->getId());
        $this->assertNotNull($accountRegularReloaded);
        $this->assertNull($accountRegularReloaded->get('type'));

        $adminMassAction = $em->getRDBRepositoryByClass(MassActionEntity::class)->getById($adminMassActionId);
        $this->assertNotNull($adminMassAction);
        $this->assertSame(MassActionEntity::STATUS_SUCCESS, $adminMassAction->getStatus());
        $this->assertSame(1, $adminMassAction->getProcessedCount());

        $accountAdminReloaded = $em->getEntityById(Account::ENTITY_TYPE, $accountForAdmin->getId());
        $this->assertNotNull($accountAdminReloaded);
        $this->assertSame('Partner', $accountAdminReloaded->get('type'));

        // 4. Re-running JobProcess on an already-Success MassAction must throw and preserve STATUS_SUCCESS.
        $threwNonPending = false;
        try {
            $job->run(JobData::create()->withTargetId($regularMassActionId));
        } catch (RuntimeException) {
            $threwNonPending = true;
        }
        $this->assertTrue($threwNonPending, 'JobProcess::run() must reject non-Pending MassAction.');

        $em->refreshEntity($regularMassAction);
        $this->assertSame(
            MassActionEntity::STATUS_SUCCESS,
            $regularMassAction->getStatus(),
            'Rejecting a non-Pending MassAction must NOT overwrite STATUS_SUCCESS with STATUS_FAILED.'
        );
    }

    public function testCategoryTreeReparentSubtreeClosureParentEditAclNonEmptyDeleteAndForUpdateLock(): void
    {
        $em = $this->getEntityManager();

        $team1 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Tree Team 1']);
        $team2 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Tree Team 2']);

        $this->createUser(['userName' => 'tree_admin', 'type' => User::TYPE_ADMIN]);
        $user1 = $this->createUser([
            'userName' => 'tree_user_1',
            'teamsIds' => [$team1->getId()],
        ], [
            'massUpdatePermission' => 'yes',
            'data' => [
                DocumentFolder::ENTITY_TYPE => [
                    'create' => 'yes',
                    'read' => 'all',
                    'edit' => 'team',
                    'delete' => 'all',
                ],
                Document::ENTITY_TYPE => [
                    'create' => 'yes',
                    'read' => 'own',
                    'edit' => 'own',
                    'delete' => 'own',
                ],
            ],
        ]);
        $user2 = $this->createUser([
            'userName' => 'tree_user_2',
            'teamsIds' => [$team2->getId()],
        ], [
            'data' => [
                Document::ENTITY_TYPE => ['create' => 'yes', 'read' => 'own'],
            ],
        ]);

        // 1. Reparenting non-leaf subtree Root -> A -> B to NewRoot must clean (Root, A) AND (Root, B).
        $root = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'Root']);
        $newRoot = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'NewRoot']);
        $nodeA = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'Node A', 'parentId' => $root->getId()]);
        $nodeB = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'Node B', 'parentId' => $nodeA->getId()]);

        $pathRepo = $em->getRDBRepository('DocumentFolderPath');
        $this->assertSame(
            1,
            $pathRepo->where(['ascendorId' => $root->getId(), 'descendorId' => $nodeB->getId()])->count()
        );

        $this->authenticate('tree_admin');
        $adminMassService = $this->getInjectableFactory()->create(Service::class);

        $moveRes = $adminMassService->process(
            DocumentFolder::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(DocumentFolder::ENTITY_TYPE, [$nodeA->getId()])),
            (object) ['parentId' => $newRoot->getId()]
        );
        $this->assertSame(1, $moveRes->getResult()->getCount());

        // Old ancestor paths (Root, A) and (Root, B) must be gone!
        $this->assertSame(
            0,
            $pathRepo->where(['ascendorId' => $root->getId(), 'descendorId' => $nodeA->getId()])->count()
        );
        $this->assertSame(
            0,
            $pathRepo->where(['ascendorId' => $root->getId(), 'descendorId' => $nodeB->getId()])->count(),
            'Reparenting non-leaf folder A must delete stale (Root, B) closure path.'
        );
        // New ancestor paths and internal subtree paths must exist.
        $this->assertSame(
            1,
            $pathRepo->where(['ascendorId' => $newRoot->getId(), 'descendorId' => $nodeA->getId()])->count()
        );
        $this->assertSame(
            1,
            $pathRepo->where(['ascendorId' => $newRoot->getId(), 'descendorId' => $nodeB->getId()])->count()
        );
        $this->assertSame(
            1,
            $pathRepo->where(['ascendorId' => $nodeA->getId(), 'descendorId' => $nodeB->getId()])->count()
        );

        // Moving A back under Root must succeed cleanly with zero duplicate-key errors.
        $moveBackRes = $adminMassService->process(
            DocumentFolder::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(DocumentFolder::ENTITY_TYPE, [$nodeA->getId()])),
            (object) ['parentId' => $root->getId()]
        );
        $this->assertSame(1, $moveBackRes->getResult()->getCount());
        $this->assertSame(
            0,
            $pathRepo->where(['ascendorId' => $newRoot->getId(), 'descendorId' => $nodeB->getId()])->count()
        );
        $this->assertSame(
            1,
            $pathRepo->where(['ascendorId' => $root->getId(), 'descendorId' => $nodeB->getId()])->count()
        );

        // 2. User1 cannot reparent Team1 folder under Team2 folder (READ-only parent) via single update or MassUpdate,
        //    and cannot delete Team1 folder containing User2's unreadable Document via single delete or MassDelete.
        $folderT1 = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'Team1 Folder',
            'teamsIds' => [$team1->getId()],
        ]);
        $folderT2 = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'Team2 ReadOnly Folder',
            'teamsIds' => [$team2->getId()],
        ]);
        $user2Doc = $em->createEntity(Document::ENTITY_TYPE, [
            'name' => 'User2 Private Doc',
            'folderId' => $folderT1->getId(),
            'assignedUserId' => $user2->getId(),
            'createdById' => $user2->getId(),
        ]);

        $this->authenticate('tree_user_1');
        $user1RecordService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(DocumentFolder::ENTITY_TYPE);
        $user1MassService = $this->getInjectableFactory()->create(Service::class);

        $threwUpdateParentAcl = false;
        try {
            $user1RecordService->update($folderT1->getId(), (object) ['parentId' => $folderT2->getId()]);
        } catch (Forbidden) {
            $threwUpdateParentAcl = true;
        }
        $this->assertTrue($threwUpdateParentAcl, 'Moving folder under read-only parent must throw Forbidden.');

        $massMoveAclRes = $user1MassService->process(
            DocumentFolder::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(DocumentFolder::ENTITY_TYPE, [$folderT1->getId()])),
            (object) ['parentId' => $folderT2->getId()]
        );
        $this->assertSame(0, $massMoveAclRes->getResult()->getCount());
        $em->refreshEntity($folderT1);
        $this->assertNull($folderT1->get('parentId'));

        $threwDeleteNonEmpty = false;
        try {
            $user1RecordService->delete($folderT1->getId());
        } catch (Forbidden) {
            $threwDeleteNonEmpty = true;
        }
        $this->assertTrue(
            $threwDeleteNonEmpty,
            'Deleting folder containing another user\'s unreadable Document must throw Forbidden.'
        );

        $massDelNonEmptyRes = $user1MassService->process(
            DocumentFolder::ENTITY_TYPE,
            'delete',
            ServiceParams::create(MassActionParams::createWithIds(DocumentFolder::ENTITY_TYPE, [$folderT1->getId()])),
            (object) []
        );
        $this->assertSame(0, $massDelNonEmptyRes->getResult()->getCount());
        $this->assertNotNull($em->getEntityById(DocumentFolder::ENTITY_TYPE, $folderT1->getId()));
        $em->refreshEntity($user2Doc);
        $this->assertSame($folderT1->getId(), $user2Doc->get('folderId'));

        // 3. Real MariaDB 2-connection FOR UPDATE NOWAIT proof that CategoryTree::save() eagerly executes FOR UPDATE.
        $dbParams = $this->getContainer()->get('config')->get('database');
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $dbParams['host'],
            $dbParams['port'] ?? 3306,
            $dbParams['dbname']
        );
        $secondPdo = new PDO($dsn, $dbParams['user'], $dbParams['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $txManager = $em->getTransactionManager();
        $txManager->start();
        $lockBlockedSecondConn = false;

        try {
            $em->createEntity(DocumentFolder::ENTITY_TYPE, [
                'name' => 'Locked Child Under NewRoot',
                'parentId' => $newRoot->getId(),
            ]);

            $secondPdo->beginTransaction();
            try {
                $stmt = $secondPdo->prepare(
                    'SELECT id FROM document_folder_path WHERE descendor_id = :id FOR UPDATE NOWAIT'
                );
                $stmt->execute([':id' => $newRoot->getId()]);
                $stmt->fetchAll();
            } catch (PDOException) {
                $lockBlockedSecondConn = true;
            } finally {
                if ($secondPdo->inTransaction()) {
                    $secondPdo->rollBack();
                }
            }
        } finally {
            $txManager->rollback();
        }

        $this->assertTrue(
            $lockBlockedSecondConn,
            'CategoryTree::save() must eagerly execute SELECT ... FOR UPDATE locking parent closure rows.'
        );
    }

    public function testIdleMassUpdateDynamicLogicRequiredEntityTypeMismatchAndEmailSendingMessageId(): void
    {
        $em = $this->getEntityManager();

        $regularUser = $this->createUser('dynlogic_mass_user', [
            'massUpdatePermission' => 'yes',
            'data' => [
                Account::ENTITY_TYPE => ['create' => 'yes', 'read' => 'all', 'edit' => 'all', 'delete' => 'all'],
            ],
        ]);
        $this->createUser(['userName' => 'dynlogic_mass_admin', 'type' => User::TYPE_ADMIN]);

        $accountForRegular = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'DynLogic Regular Acc']);
        $accountForAdmin = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'DynLogic Admin Acc']);

        // Dynamic logic: description is required ONLY when current user is $regularUser (NOT system, NOT admin).
        $metadata = $this->getContainer()->get('metadata');
        $metadata->set('logicDefs', Account::ENTITY_TYPE, [
            'fields' => [
                'description' => [
                    'required' => [
                        'conditionGroup' => [
                            (object) [
                                'type' => 'equals',
                                'attribute' => '$user.id',
                                'value' => $regularUser->getId(),
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        $metadata->save();

        $this->getContainer()->get('dataManager')->clearCache();
        $this->getContainer()->get('dataManager')->rebuildMetadata();
        $this->reCreateApplication(reuse: false);

        // 1. Enqueue idle MassUpdate as regularUser (without description -> must fail dynamic-logic required).
        $this->authenticate('dynlogic_mass_user');
        $regularMass = $this->getInjectableFactory()->create(Service::class)->process(
            Account::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(Account::ENTITY_TYPE, [$accountForRegular->getId()]))
                ->withIsIdle(true),
            (object) ['type' => 'Customer']
        );

        // 2. Positive control: enqueue idle MassUpdate as admin (description NOT required for admin).
        $this->authenticate('dynlogic_mass_admin');
        $adminMass = $this->getInjectableFactory()->create(Service::class)->process(
            Account::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(Account::ENTITY_TYPE, [$accountForAdmin->getId()]))
                ->withIsIdle(true),
            (object) ['type' => 'Partner']
        );

        // 3. Execute under genuine 'system' user context.
        $this->authenticate(null);
        $this->assertSame('system', $this->getContainer()->getByClass(User::class)->getId());

        $job = $this->getInjectableFactory()->create(JobProcess::class);
        $job->run(JobData::create()->withTargetId($regularMass->getId()));
        $job->run(JobData::create()->withTargetId($adminMass->getId()));

        $em = $this->getEntityManager();
        $regularEntity = $em->getRDBRepositoryByClass(MassActionEntity::class)->getById($regularMass->getId());
        $this->assertNotNull($regularEntity);
        $this->assertSame(
            0,
            $regularEntity->getProcessedCount(),
            'FieldValidationManager dynamic-logic required must evaluate $user.id against initiating user, not system.'
        );
        $this->assertNull($em->getEntityById(Account::ENTITY_TYPE, $accountForRegular->getId())?->get('type'));

        $adminEntity = $em->getRDBRepositoryByClass(MassActionEntity::class)->getById($adminMass->getId());
        $this->assertNotNull($adminEntity);
        $this->assertSame(1, $adminEntity->getProcessedCount());
        $this->assertSame('Partner', $em->getEntityById(Account::ENTITY_TYPE, $accountForAdmin->getId())?->get('type'));

        // 4. MassAction entityType mismatch between DB column and params must fail and mark STATUS_FAILED.
        $mismatchMass = $em->createEntity(MassActionEntity::ENTITY_TYPE, [
            'entityType' => Account::ENTITY_TYPE,
            'action' => 'update',
            'status' => MassActionEntity::STATUS_PENDING,
            'params' => base64_encode(serialize(MassActionParams::createWithIds(Contact::ENTITY_TYPE, ['nonexistent']))),
            'data' => (object) ['lastName' => 'Tampered'],
            'createdById' => $regularUser->getId(),
        ]);

        $mismatchMessage = null;
        try {
            $job->run(JobData::create()->withTargetId($mismatchMass->getId()));
        } catch (RuntimeException $e) {
            $mismatchMessage = $e->getMessage();
        }
        $this->assertNotNull($mismatchMessage, 'JobProcess must reject params entityType differing from DB entityType.');
        $this->assertStringContainsString('entityType mismatch', $mismatchMessage);
        $em->refreshEntity($mismatchMass);
        $this->assertSame(MassActionEntity::STATUS_FAILED, $mismatchMass->getStatus());

        // 5. MassUpdate on an Email in STATUS_SENDING must be rejected (count = 0),
        //    preserving its existing messageId, status, and parentId.
        $this->authenticate('dynlogic_mass_admin');
        $originalMessageId = '<preserved-msg-12345@example.invalid>';
        $sendingEmail = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Sending Email',
            'status' => Email::STATUS_SENDING,
            'messageId' => $originalMessageId,
        ]);

        $emailMassRes = $this->getInjectableFactory()->create(Service::class)->process(
            Email::ENTITY_TYPE,
            'update',
            ServiceParams::create(MassActionParams::createWithIds(Email::ENTITY_TYPE, [$sendingEmail->getId()])),
            (object) [
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => $accountForAdmin->getId(),
            ]
        );
        $this->assertSame(
            0,
            $emailMassRes->getResult()->getCount(),
            'MassUpdate on an Email in Sending status must be rejected by Email\\BeforeUpdate.'
        );
        $em->refreshEntity($sendingEmail);
        $this->assertSame(Email::STATUS_SENDING, $sendingEmail->getStatus());
        $this->assertNull($sendingEmail->get('parentId'));
        $this->assertSame(
            $originalMessageId,
            $sendingEmail->get('messageId'),
            'MassUpdate on an Email in Sending status must NOT regenerate its messageId.'
        );
    }
}
