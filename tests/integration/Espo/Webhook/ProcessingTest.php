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

namespace tests\integration\Espo\Webhook;

use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Webhook\Queue;
use Espo\Core\Webhook\Sender;
use Espo\Entities\User;
use Espo\Entities\Webhook;
use Espo\Entities\WebhookQueueItem;
use Espo\Modules\Crm\Entities\Account;
use Espo\ORM\EntityManager;
use tests\integration\Core\BaseTestCase;

class ProcessingTest extends BaseTestCase
{
    public function testProcessing1(): void
    {
        $user = $this->createUser(
            [
                'userName' => 'test',
                'password' => '1',
            ],
            [
                'data' => [
                    'Webhook' => true,
                    'Account' => [
                        'create' => 'yes',
                        'read' => 'own',
                    ],
                ],
            ]
        );

        $em = $this->getContainer()->getByClass(EntityManager::class);

        $em->createEntity(Webhook::ENTITY_TYPE, [
            'event' => 'Account.create',
            'userId' => $user->getId(),
            'url' => 'https://test.com',
            'skipOwn' => true,
        ]);

        $em->createEntity(Webhook::ENTITY_TYPE, [
            'event' => 'Account.update',
            'userId' => $user->getId(),
            'url' => 'https://test.com',
            'skipOwn' => true,
        ]);

        $this->getDataManager()->clearCache();

        $this->authenticate(null);

        $em = $this->getEntityManager();

        $account1 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'test1',
            'assignedUserId' => $user->getId(),
        ]);

        $account2 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'test2',
            'assignedUserId' => $user->getId(),
        ]);

        $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'test3',
        ]);

        $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'test_skip',
            'assignedUserId' => $user->getId(),
        ], [SaveOption::CREATED_BY_ID => $user->getId()]);

        $dataList1 = [
            $account1->getValueMap(),
            $account2->getValueMap(),
        ];

        $account1->set('name', 'test-1-changed');
        $em->saveEntity($account1);

        $account1->set('description', 'test-skip');
        $em->saveEntity($account1, [SaveOption::MODIFIED_BY_ID => $user->getId()]);

        $dataList2 = [
            (object) [
                'name' => $account1->get('name'),
                'modifiedById' => 'system',
                'modifiedByName' => 'System',
                'id' => $account1->getId(),
            ],
        ];

        $sender = $this->createMock(Sender::class);

        $queue = $this->getContainer()
            ->getByClass(InjectableFactory::class)
            ->createWith(Queue::class, [
                'sender' => $sender,
            ]);

        $invokedCount = $this->exactly(2);

        $notSame = false;

        $sender
            ->expects($invokedCount)
            ->method('send')
            ->willReturnCallback(function (Webhook $webhook, $dataList) use ($invokedCount, $dataList1, $dataList2, &$notSame) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    if (count($dataList) !== count($dataList1)) {
                        $notSame = true;
                    }

                    if ('Account.create' !== $webhook->getEvent()) {
                        $notSame = true;
                    }

                    return 200;
                }

                if ($invokedCount->numberOfInvocations() === 2) {
                    if (count($dataList) !== count($dataList2)) {
                        $notSame = true;
                    }

                    if ('Account.update' !== $webhook->getEvent()) {
                        $notSame = true;
                    }

                    return 200;
                }

                return 0;
            });

        $queue->process();
        $queue->process();

        $this->assertFalse($notSame);
    }

    public function testProcessing2(): void
    {
        $user = $this->createUser(
            [
                'userName' => 'test',
                'password' => '1',
            ],
            [
                'data' => [
                    'Webhook' => true,
                    'Account' => [
                        'create' => 'yes',
                        'read' => 'own',
                    ],
                ],
            ]
        );

        $this->getDataManager()->clearCache();

        $this->authenticate(null);

        $em = $this->getEntityManager();

        $account1 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'test1',
            'assignedUserId' => $user->getId(),
        ]);

        $account2 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'test2',
            'assignedUserId' => $user->getId(),
        ]);

        $em->createEntity(Webhook::ENTITY_TYPE, [
            'event' => 'Account.delete',
            'userId' => $user->getId(),
            'url' => 'https://test.com',
            'skipOwn' => true,
        ]);

        $this->getDataManager()->clearCache();

        $this->authenticate(null);

        $em = $this->getEntityManager();

        $em->removeEntity($account1);
        $em->removeEntity($account2, [SaveOption::MODIFIED_BY_ID => $user->getId()]);

        $sender = $this->createMock(Sender::class);

        $queue = $this->getInjectableFactory()
            ->createWith(Queue::class, [
                'sender' => $sender,
            ]);

        $dataList1 = [
            (object) [
                'id' => $account1->getId(),
            ]
        ];

        $invokedCount = $this->exactly(1);

        $notSame = false;

        $sender
            ->expects($invokedCount)
            ->method('send')
            ->willReturnCallback(function (Webhook $webhook, $dataList) use ($invokedCount, $dataList1, &$notSame) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    if ('Account.delete' !== $webhook->getEvent()) {
                        $notSame = true;
                    }

                    if (json_encode($dataList) !== json_encode($dataList1)) {
                        $notSame = true;
                    }

                    return 200;
                }

                return 0;
            });

        $queue->process();
        $queue->process();

        $this->assertFalse($notSame);
    }

    public function testProcessing3(): void
    {
        $user = $this->createUser(
            [
                'userName' => 'test',
                'password' => '1',
            ],
            [
                'data' => [
                    'Webhook' => true,
                    'Account' => [
                        'create' => 'yes',
                        'read' => 'own',
                    ],
                ],
            ]
        );


        $em = $this->getEntityManager();

        $account1 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'test1',
            'assignedUserId' => $user->getId(),
        ]);

        $em->createEntity(Webhook::ENTITY_TYPE, [
            'event' => 'Account.fieldUpdate.name',
            'userId' => $user->getId(),
            'url' => 'https://test.com',
        ]);

        $this->getDataManager()->clearCache();

        $this->authenticate(null);

        $em = $this->getEntityManager();

        $account1->set('name', 'test-1-changed');

        $em->saveEntity($account1);

        $dataList1 = [
            (object) [
                'id' => $account1->getId(),
                'name' => 'test-1-changed',
            ]
        ];

        $sender = $this->createMock(Sender::class);

        $queue = $this->getInjectableFactory()
            ->createWith(Queue::class, [
                'sender' => $sender,
            ]);

        $invokedCount = $this->exactly(1);

        $notSame = false;

        $sender
            ->expects($invokedCount)
            ->method('send')
            ->willReturnCallback(function (Webhook $webhook, $dataList) use ($invokedCount, $dataList1, &$notSame) {
                if ($invokedCount->numberOfInvocations() === 1) {
                    if (json_encode($dataList) !== json_encode($dataList1)) {
                        $notSame = true;
                    }

                    if ('Account.fieldUpdate.name' !== $webhook->getEvent()) {
                        $notSame = true;
                    }

                    return 200;
                }

                return 0;
            });

        $queue->process();
        $queue->process();

        $this->assertFalse($notSame);
    }

    public function testDeactivatedPortalAndForbiddenFieldUpdateWebhooksAreBlocked(): void
    {
        $activeApiUser = $this->createUser(
            [
                'userName' => 'wh_active_api',
                'type' => User::TYPE_API,
            ],
            [
                'data' => [
                    'Account' => [
                        'read' => 'all',
                    ],
                ],
            ]
        );
        $inactiveApiUser = $this->createUser(
            [
                'userName' => 'wh_inactive_api',
                'type' => User::TYPE_API,
            ],
            [
                'data' => [
                    'Account' => [
                        'read' => 'all',
                    ],
                ],
            ]
        );
        $restrictedFieldUser = $this->createUser(
            [
                'userName' => 'wh_restricted_field',
                'type' => User::TYPE_API,
            ],
            [
                'data' => [
                    'Account' => [
                        'read' => 'all',
                    ],
                ],
                'fieldData' => [
                    'Account' => [
                        'description' => [
                            'read' => 'no',
                            'edit' => 'no',
                        ],
                    ],
                ],
            ]
        );

        $portalUser = $this->createUser([
            'userName' => 'wh_portal_user',
            'type' => User::TYPE_PORTAL,
        ]);

        $em = $this->getEntityManager();

        $whActive = $em->createEntity(Webhook::ENTITY_TYPE, [
            'event' => 'Account.create',
            'userId' => $activeApiUser->getId(),
            'url' => 'https://active.example.test/hook',
        ]);
        $whInactive = $em->createEntity(Webhook::ENTITY_TYPE, [
            'event' => 'Account.create',
            'userId' => $inactiveApiUser->getId(),
            'url' => 'https://inactive.example.test/hook',
        ]);
        $whPortal = $em->createEntity(Webhook::ENTITY_TYPE, [
            'event' => 'Account.create',
            'userId' => $portalUser->getId(),
            'url' => 'https://portal.example.test/hook',
        ]);
        $whFieldForbidden = $em->createEntity(Webhook::ENTITY_TYPE, [
            'event' => 'Account.fieldUpdate.description',
            'userId' => $restrictedFieldUser->getId(),
            'url' => 'https://forbidden-field.example.test/hook',
        ]);

        // Deactivate API user after webhook creation.
        $inactiveApiUser->set('isActive', false);
        $em->saveEntity($inactiveApiUser);

        $this->getDataManager()->clearCache();
        $this->authenticate(null);

        $em = $this->getEntityManager();
        $account = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Top Secret Account',
            'description' => 'Initial Secret',
        ]);
        $account->set('description', 'Updated Secret');
        $em->saveEntity($account);

        $deliveredWebhookIds = [];
        $sender = $this->createMock(Sender::class);
        $sender->method('send')->willReturnCallback(
            static function (Webhook $webhook) use (&$deliveredWebhookIds): int {
                $deliveredWebhookIds[] = $webhook->getId();

                return 200;
            }
        );

        $queue = $this->getInjectableFactory()->createWith(Queue::class, [
            'sender' => $sender,
        ]);

        $queue->process();
        $queue->process();

        $this->assertSame(
            [$whActive->getId()],
            $deliveredWebhookIds,
            'Only active authorized webhook must deliver; deactivated and forbidden fieldUpdate webhooks must be blocked.'
        );

        // Verify blocked queue items were purged rather than retried forever.
        $remainingBlocked = $em->getRDBRepositoryByClass(WebhookQueueItem::class)
            ->where([
                'webhookId' => [$whInactive->getId(), $whPortal->getId(), $whFieldForbidden->getId()],
            ])
            ->count();
        $this->assertSame(0, $remainingBlocked);
    }

    public function testNullEntityTypeWebhookDoesNotThrowTypeError(): void
    {
        $user = $this->createUser([
            'userName' => 'wh_null_entity_user',
        ], [
            'data' => [
                'Webhook' => true,
                'Account' => ['read' => 'all'],
            ],
            'fieldData' => [
                'Account' => [
                    'description' => ['read' => 'no'],
                ],
            ],
        ]);

        $em = $this->getEntityManager();
        $whAllowed = $em->createEntity(Webhook::ENTITY_TYPE, [
            'event' => 'Account.create',
            'userId' => $user->getId(),
            'url' => 'https://null-allowed.example.test/hook',
        ]);
        $whForbiddenField = $em->createEntity(Webhook::ENTITY_TYPE, [
            'event' => 'Account.fieldUpdate.description',
            'userId' => $user->getId(),
            'url' => 'https://null-forbidden.example.test/hook',
        ]);

        // Force entity_type = NULL directly in DB (simulating legacy/raw row where hooksDisabled=true).
        $nullQuery = $em->getQueryBuilder()
            ->update()
            ->in(Webhook::ENTITY_TYPE)
            ->set(['entityType' => null])
            ->where(['id' => [$whAllowed->getId(), $whForbiddenField->getId()]])
            ->build();
        $em->getQueryExecutor()->execute($nullQuery);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Null EntityType Target',
            'description' => 'Forbidden Desc',
        ]);

        $em->createEntity(WebhookQueueItem::ENTITY_TYPE, [
            'webhookId' => $whAllowed->getId(),
            'event' => 'Account.create',
            'targetId' => $account->getId(),
            'targetType' => Account::ENTITY_TYPE,
            'status' => 'Pending',
            'data' => (object) ['id' => $account->getId(), 'name' => 'Null EntityType Target', 'description' => 'Forbidden Desc'],
        ]);
        $em->createEntity(WebhookQueueItem::ENTITY_TYPE, [
            'webhookId' => $whForbiddenField->getId(),
            'event' => 'Account.fieldUpdate.description',
            'targetId' => $account->getId(),
            'targetType' => Account::ENTITY_TYPE,
            'status' => 'Pending',
            'data' => (object) ['id' => $account->getId(), 'description' => 'Forbidden Desc'],
        ]);

        $this->authenticate(null);

        $delivered = [];
        $sender = $this->createMock(Sender::class);
        $sender->method('send')->willReturnCallback(
            static function (Webhook $webhook, array $dataList) use (&$delivered): int {
                $delivered[$webhook->getId()] = $dataList;

                return 200;
            }
        );

        $queue = $this->getInjectableFactory()->createWith(Queue::class, [
            'sender' => $sender,
        ]);

        $queue->process();
        $queue->process();

        $this->assertArrayHasKey(
            $whAllowed->getId(),
            $delivered,
            'Webhook with SQL NULL entity_type must fall back to event prefix without TypeError.'
        );
        $this->assertArrayNotHasKey(
            'description',
            (array) ($delivered[$whAllowed->getId()][0] ?? []),
            'Forbidden attribute must still be stripped when entity_type is NULL.'
        );
        $this->assertArrayNotHasKey(
            $whForbiddenField->getId(),
            $delivered,
            'fieldUpdate webhook on forbidden field with NULL entity_type must be blocked.'
        );
    }
}
