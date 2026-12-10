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

namespace tests\integration\Espo\Core\Select;

use Espo\Core\Acl\Table;
use Espo\Core\Application;
use Espo\Core\Container;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Classes\Select\Email\AdditionalAppliers\Main as EmailAdditionalApplier;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Select\Where\ItemBuilder;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Entities\Email;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Join\JoinType;
use Espo\ORM\Query\Select;
use tests\integration\Core\BaseTestCase;

class SelectBuilderTest extends BaseTestCase
{
    /**
     * @var SelectBuilderFactory
     */
    private $factory;

    private ?User $user = null;
    private $contact;
    private $account;

    protected function setUp(): void
    {
        parent::setUp();

        $injectableFactory = $this->getContainer()->getByClass(InjectableFactory::class);

        $this->factory = $injectableFactory->create(SelectBuilderFactory::class);
    }

    protected function initTest(array $aclData = [], bool $skipLogin = false) : Application
    {
        $this->createUser('tester', [
            'data' => $aclData,
        ]);

        if (!$skipLogin) {
            $this->authenticate('tester');
        }

        $injectableFactory = $this->getInjectableFactory();

        $this->factory = $injectableFactory->create(SelectBuilderFactory::class);

        $this->user = $this->getContainer()->getByClass(User::class);

        return $this->getApplication();
    }

    protected function initTestPortal(array $aclData = [], bool $skipLogin = false): Application
    {
        $em = $this->getEntityManager();

        $this->contact = $em->createEntity('Contact', []);
        $this->account = $em->createEntity('Account', []);
        $portal = $em->createEntity('Portal', [
            'name' => 'Portal',
        ]);

        $this->createUser(
            [
                'userName' => 'tester',
                'portalsIds' => [$portal->getId()],
                'contactId' => $this->contact->getId(),
                'accountsIds' => [$this->account->getId()],
            ],
            [
                'data' => $aclData,
            ],
            true
        );

        if (!$skipLogin) {
            $this->auth(userName: 'tester', portalId: $portal->getId());
        }

        $app = $this->createApplication(reuse: true);

        $this->setApplication($app);

        $this->factory = $this->getInjectableFactory()->create(SelectBuilderFactory::class);
        $this->user = $this->getContainer()->getByClass(User::class);

        return $app;
    }

    public function testBuild1()
    {
        $app = $this->initTest(
            [
                'Account' => [
                    'read' => 'team',
                ],
            ]
        );

        $container = $app->getContainer();

        $userId = $container->getByClass(User::class)->getId();

        $builder = $this->factory->create();

        $searchParams = SearchParams::fromRaw([
            'orderBy' => 'name',
            'order' => SearchParams::ORDER_DESC,
            'primaryFilter' => 'customers',
            'boolFilterList' => ['onlyMy'],
            'where' => [
                [
                    'type' => 'equals',
                    'attribute' => 'name',
                    'value' => 'test',
                ],
                [
                    'type' => 'before',
                    'attribute' => 'createdAt',
                    'value' => '2020-12-12 10:00',
                    'dateTime' => true,
                ],
            ],
        ]);

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Account')
            ->withStrictAccessControl()
            ->withSearchParams($searchParams)
            ->build();

        $raw = $query->getRaw();

        $expected = [
            'from' => 'Account',
            'orderBy' => [
                [
                    'name',
                    'DESC',
                ],
                [
                    'id',
                    'DESC',
                ],
            ],
            'whereClause' => [
                'id=s' => Select::fromRaw([
                    'select' => [
                        'id',
                    ],
                    'from' => 'Account',
                    'joins' => [
                        [
                            'EntityTeam',
                            'entityTeam',
                            [
                                'entityTeam.entityId:' => 'id',
                                'entityTeam.entityType' => 'Account',
                                'entityTeam.deleted' => false,
                            ],
                            ['type' => JoinType::left]
                        ],
                    ],
                    'whereClause' => [
                        'OR' =>
                            [
                                'entityTeam.teamId' => [],
                                'assignedUserId' => $userId,
                            ],
                    ],
                ]),
                'OR' => [
                    'assignedUserId=' => $userId,
                ],
                'type' => 'Customer',
                [
                    'name=' => 'test',
                ],
                [
                    'createdAt<' => '2020-12-12 10:00:00',
                ],
            ],
        ];

        $this->assertEquals($expected, $raw);
    }

    public function testBuild2()
    {
        $app = $this->initTest(
            [
                'Meeting' => [
                    'read' => 'team',
                ],
            ]
        );

        $container = $app->getContainer();

        $userId = $container->getByClass(User::class)->getId();

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Meeting')
            ->withStrictAccessControl()
            ->build();

        $raw = $query->getRaw();

        $expected = [
            'from' => 'Meeting',
            'whereClause' =>
                [
                    'id=s' => Select::fromRaw([
                        'select' =>
                            [
                                0 => 'id',
                            ],
                        'from' => 'Meeting',
                        'joins' =>
                            [
                                0 =>
                                    [
                                        'EntityTeam',
                                        'entityTeam',
                                            [
                                                'entityTeam.entityId:' => 'id',
                                                'entityTeam.entityType' => 'Meeting',
                                                'entityTeam.deleted' => false,
                                            ],
                                        ['type' => JoinType::left]
                                    ],
                                1 =>
                                    [
                                        'MeetingUser',
                                        'usersMiddle',
                                        [
                                            'usersMiddle.meetingId:' => 'id',
                                            'usersMiddle.deleted' => false,
                                        ],
                                        ['type' => JoinType::left]
                                    ],
                            ],
                        'whereClause' =>
                            [
                                'OR' =>
                                    [

                                            [
                                                'entityTeam.teamId=' => [],
                                            ],

                                            [
                                                'usersMiddle.userId=' => $userId,
                                            ],

                                            [
                                                'assignedUserId=' => $userId,
                                            ],
                                    ],
                            ],
                    ]),
                ],
        ];

        $this->assertEquals($expected, $raw);
    }

    public function testEmailAccessFilterOnlyOwn()
    {
        $app = $this->initTest(
            [
                'Email' => [
                    'read' => 'own',
                ],
            ]
        );

        $container = $app->getContainer();

        $userId = $container->getByClass(User::class)->getId();

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Email')
            ->withStrictAccessControl()
            ->build();

        $raw = $query->getRaw();

        $expected = [
            'from' => 'Email',
            'joins' =>
                [
                        [
                            'EmailUser',
                            Email::ALIAS_INBOX,
                            [
                                Email::ALIAS_INBOX . '.emailId:' => 'id',
                                Email::ALIAS_INBOX . '.deleted' => false,
                                Email::ALIAS_INBOX . '.userId' => $userId,
                            ],
                            ['type' => JoinType::left]
                        ],
                ],
            'whereClause' =>
                [
                    Email::ALIAS_INBOX . '.userId' => $userId,
                ]
        ];

        $this->assertEquals($expected, $raw);
    }

    public function testEmailAccessFilterOnlyTeam()
    {
        $app = $this->initTest(
            [
                'Email' => [
                    'read' => 'team',
                ],
            ]
        );

        $container = $app->getContainer();

        $userId = $container->getByClass(User::class)->getId();

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Email')
            ->withStrictAccessControl()
            ->build();

        $raw = $query->getRaw();

        $expected = [
            'from' => 'Email',
            'whereClause' =>
                [
                    'id=s' =>
                        Select::fromRaw([
                            'select' =>
                                [
                                    0 => 'id',
                                ],
                            'from' => 'Email',
                            'joins' =>
                                [
                                    0 =>
                                        [
                                            'EntityTeam',
                                            'entityTeam',
                                                [
                                                    'entityTeam.entityId:' => 'id',
                                                    'entityTeam.entityType' => 'Email',
                                                    'entityTeam.deleted' => false,
                                                ],
                                            ['type' => JoinType::left]
                                        ],
                                    1 =>
                                        [
                                            'EmailUser',
                                            Email::ALIAS_INBOX,
                                                [
                                                    Email::ALIAS_INBOX . '.emailId:' => 'id',
                                                    Email::ALIAS_INBOX . '.deleted' => false,
                                                    Email::ALIAS_INBOX . '.userId' => $userId,
                                                ],
                                            ['type' => JoinType::left]
                                        ],
                                ],
                            'whereClause' =>
                                [
                                    'OR' =>
                                        [
                                            'entityTeam.teamId' => [],
                                            Email::ALIAS_INBOX . '.userId' => $userId,
                                        ],
                                ],
                        ]),
                ],
        ];

        $this->assertEquals($expected, $raw);
    }

    public function testEmailAccessFilterOnlyAccount(): void
    {
        $this->initTestPortal(
            [
                'Email' => [
                    'read' => 'account',
                ],
            ]
        );

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Email')
            ->withStrictAccessControl()
            ->build();

        $raw = $query->getRaw();

        /** @noinspection PhpArrayWriteIsNotUsedInspection */
        $expected = [
            'from' => 'Email',
            'joins' => [
                [
                    'EmailUser',
                    Email::ALIAS_INBOX,
                    [
                        Email::ALIAS_INBOX . '.emailId:' => 'id',
                        Email::ALIAS_INBOX . '.deleted' => false,
                        Email::ALIAS_INBOX . '.userId' => $this->user->getId(),
                    ],
                    ['type' => JoinType::left]
                ],
            ],
            'whereClause' => [
                'OR' => [
                    Email::ALIAS_INBOX . '.userId' => $this->user->getId(),
                    'accountId' => [$this->account->getId()],
                    [
                        'parentType' => 'Contact',
                        'parentId' => $this->contact->getId(),
                    ]
                ],
            ],
        ];

        $this->assertEquals($expected['whereClause'], $raw['whereClause']);
        $this->assertEquals($expected['joins'], $raw['joins']);
    }

    public function testEmailAccessFilterOnlyContact(): void
    {
        $this->initTestPortal(
            [
                'Email' => [
                    'read' => 'contact',
                ],
            ]
        );

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Email')
            ->withStrictAccessControl()
            ->build();

        $raw = $query->getRaw();

        /** @noinspection PhpArrayWriteIsNotUsedInspection */
        $expected = [
            'from' => 'Email',
            'joins' => [
                [
                    'EmailUser',
                    Email::ALIAS_INBOX,
                    [
                        Email::ALIAS_INBOX . '.emailId:' => 'id',
                        Email::ALIAS_INBOX . '.deleted' => false,
                        Email::ALIAS_INBOX . '.userId' => $this->user->getId(),
                    ],
                    ['type' => JoinType::left]
                ],
            ],
            'whereClause' => [
                'OR' => [
                    Email::ALIAS_INBOX . '.userId' => $this->user->getId(),
                    [
                        'parentType' => 'Contact',
                        'parentId' => $this->contact->getId(),
                    ]
                ],
            ],
        ];

        $this->assertEquals($expected['whereClause'], $raw['whereClause']);
        $this->assertEquals($expected['joins'], $raw['joins']);
    }

    public function testBuildDefaultOrder()
    {
        $this->initTest();

        $searchParams = SearchParams::fromRaw([]);

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Meeting')
            ->withSearchParams($searchParams)
            ->build();

        $raw = $query->getRaw();

        $expectedOrderBy = [
            ['dateStart', 'DESC'],
            ['id', 'DESC'],
        ];

        $this->assertEquals($expectedOrderBy, $raw['orderBy']);
    }

    public function testBuildMeetingDateTime()
    {
        $this->initTest();

        $searchParams = SearchParams::fromRaw([
            'where' => [
                [
                    'type' => 'on',
                    'attribute' => 'dateStart',
                    'value' => '2020-12-12',
                    'dateTime' => true,
                ],
            ],
        ]);

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Meeting')
            ->withSearchParams($searchParams)
            ->build();

        $raw = $query->getRaw();

        $expectedWhereClause = [
            'OR' => [
                [
                    'dateStartDate=' => '2020-12-12',
                ],
                [
                    'AND' => [
                        [
                            'AND' => [
                                'dateStart>=' => '2020-12-12 00:00:00',
                                'dateStart<=' => '2020-12-12 23:59:59',
                            ],
                        ],
                        [
                            'dateStartDate=' => null,
                        ],
                    ],
                ],
            ],
        ];

        $this->assertEquals($expectedWhereClause, $raw['whereClause']);
    }

    public function testEmailInbox(): void
    {
        $app = $this->initTest();

        $container = $app->getContainer();

        $userId = $container->getByClass(User::class)->getId();

        $emailAddressId = $this->createUserEmailAddress($container);

        $searchParams = SearchParams::fromRaw([
            'where' => [
                [
                    'type' => 'inFolder',
                    'attribute' => 'folderId',
                    'value' => 'inbox',
                ],
            ],
        ]);

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Email')
            ->withSearchParams($searchParams)
            ->withAdditionalApplierClassNameList([
                EmailAdditionalApplier::class,
            ])
            ->build();

        $raw = $query->getRaw();

        $expectedWhereClause = [
            Email::ALIAS_INBOX . '.inTrash' => false,
            Email::ALIAS_INBOX . '.inArchive' => false,
            Email::ALIAS_INBOX . '.folderId' => null,
            Email::ALIAS_INBOX . '.userId' => $userId,
            [
                'status' => ['Archived', 'Sent'],
                'groupFolderId' => null,
            ],
            'fromEmailAddressId!=' => [$emailAddressId],
            [
                'OR' => [
                    'status' => 'Archived',
                    'createdById!=' => $userId,
                ],
            ],
        ];

        $joins = [
            [
                'EmailUser',
                Email::ALIAS_INBOX,
                [
                    Email::ALIAS_INBOX . '.emailId:' => 'id',
                    Email::ALIAS_INBOX . '.deleted' => false,
                    Email::ALIAS_INBOX . '.userId' => $this->user->getId(),
                ],
                ['type' => JoinType::left]
            ],
        ];

        $expectedSelect = [
            '*',
            [Email::ALIAS_INBOX . '.isRead', 'isRead'],
            [Email::ALIAS_INBOX . '.isImportant', 'isImportant'],
            [Email::ALIAS_INBOX . '.inTrash', 'inTrash'],
            [Email::ALIAS_INBOX . '.inArchive', 'inArchive'],
            [Email::ALIAS_INBOX . '.folderId', 'folderId'],
        ];

        $this->assertEquals($expectedWhereClause, $raw['whereClause']);
        $this->assertEquals($joins, $raw['joins']);
        $this->assertEquals($expectedSelect, $raw['select']);
    }

    public function testEmailSent()
    {
        $app = $this->initTest();

        $container = $app->getContainer();

        $userId = $container->getByClass(User::class)->getId();

        $emailAddressId = $this->createUserEmailAddress($container);

        $searchParams = SearchParams::fromRaw([
            'where' => [
                [
                    'type' => 'inFolder',
                    'attribute' => 'folderId',
                    'value' => 'sent',
                ],
            ],
        ]);

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Email')
            ->withSearchParams($searchParams)
            ->build();

        $raw = $query->getRaw();

        $expectedWhereClause = [
            'OR' => [
                'fromEmailAddressId' => [$emailAddressId],
                [
                    'status' => Email::STATUS_SENT,
                    'createdById' => $userId,
                ]
            ],
            [
                'status!=' => Email::STATUS_DRAFT,
            ],
            Email::ALIAS_INBOX . '.inTrash' => false,
            [
                'OR' => [
                    'groupFolderId' => null,
                    'groupFolderId!=' => Email::GROUP_STATUS_FOLDER_TRASH,
                ]
            ]
        ];

        $expectedJoins = [
            [
                'EmailUser',
                Email::ALIAS_INBOX,
                [
                    Email::ALIAS_INBOX . '.emailId:' => 'id',
                    Email::ALIAS_INBOX . '.deleted' => false,
                    Email::ALIAS_INBOX . '.userId' => $this->user->getId(),
                ],
                ['type' => JoinType::left]
            ],
        ];

        $this->assertEquals($expectedWhereClause, $raw['whereClause']);
        $this->assertEquals($expectedJoins, $raw['joins']);
    }

    public function testEmailEmailAddressEquals()
    {
        $app = $this->initTest();

        $em = $app->getContainer()->getByClass(EntityManager::class);

        $emailAddress = $em->createEntity('EmailAddress', [
           'name' => 'test@test.com',
        ]);

        $searchParams = SearchParams::fromRaw([
            'where' => [
                [
                    'type' => 'equals',
                    'attribute' => 'emailAddress',
                    'value' => 'test@test.com',
                ],
            ],
        ]);

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Email')
            ->withSearchParams($searchParams)
            ->build();

        $raw = $query->getRaw();

        $this->assertEquals($emailAddress->getId(), $raw['whereClause']['OR'][0]['fromEmailAddressId=']);
    }

    public function testEmailFromEquals()
    {
        $app = $this->initTest();

        $em = $app->getContainer()->getByClass(EntityManager::class);

        $emailAddress = $em->createEntity('EmailAddress', [
           'name' => 'test@test.com',
        ]);

        $searchParams = SearchParams::fromRaw([
            'where' => [
                [
                    'type' => 'equals',
                    'attribute' => 'from',
                    'value' => 'test@test.com',
                ],
            ],
        ]);

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Email')
            ->withSearchParams($searchParams)
            ->build();

        $raw = $query->getRaw();

        $expectedWhereClause = [
            'fromEmailAddressId' => $emailAddress->getId(),
        ];

        $this->assertEquals($expectedWhereClause, $raw['whereClause']);
    }

    public function testEmailBoolOnlyMy()
    {
        $this->initTest();

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Email')
            ->withBoolFilter('onlyMy')
            ->build();

        $raw = $query->getRaw();

        $expectedWhereClause = [
            'OR' => [
                [
                    Email::ALIAS_INBOX . '.userId' => $this->user->getId(),
                ],
            ],
        ];

        $this->assertEquals($expectedWhereClause, $raw['whereClause']);
    }

    public function testEmailTextSearch1()
    {
        $app = $this->initTest();

        $emailAddressId = $this->createUserEmailAddress($app->getContainer());

        $builder = $this->factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from('Email')
            ->withTextFilter('test@test.com')
            ->build();

        $raw = $query->getRaw();

        $expectedWhereClause = [
            'OR' => [
                [
                    'fromEmailAddressId=' => $emailAddressId,
                ],
                [
                    'EXISTS' => Select::fromRaw([
                        'from' => 'EmailEmailAddress',
                        'fromAlias' => 'sq',
                        'whereClause' => [
                            'sq.emailId=:' => 'email.id',
                            'emailAddressId' => $emailAddressId,
                        ],
                    ]),
                ],
            ],
        ];

        $this->assertEquals($expectedWhereClause, $raw['whereClause']);
    }

    public function testWhereMany(): void
    {
        $em = $this->getEntityManager();

        $account1 = $em->createEntity(Account::ENTITY_TYPE);
        $account2 = $em->createEntity(Account::ENTITY_TYPE);

        $em->createEntity(Opportunity::ENTITY_TYPE, [
            'accountId' => $account1->getId(),
            'stage' => Opportunity::STAGE_CLOSED_WON,
        ]);

        $em->createEntity(Opportunity::ENTITY_TYPE, [
            'accountId' => $account1->getId(),
            'stage' => Opportunity::STAGE_CLOSED_WON,
        ]);

        $em->createEntity(Opportunity::ENTITY_TYPE, [
            'accountId' => $account1->getId(),
            'stage' => Opportunity::STAGE_CLOSED_LOST,
        ]);

        $em->createEntity(Opportunity::ENTITY_TYPE, [
            'accountId' => $account2->getId(),
            'stage' => Opportunity::STAGE_CLOSED_LOST,
        ]);

        $factory = $this->getInjectableFactory()->create(SelectBuilderFactory::class);

        $builder = $factory->create();

        /** @noinspection PhpUnhandledExceptionInspection */
        $query = $builder
            ->from(Account::ENTITY_TYPE)
            ->withWhere(
                ItemBuilder::create()
                    ->setAttribute('opportunities.stage')
                    ->setType(Type::EQUALS)
                    ->setValue(Opportunity::STAGE_CLOSED_WON)
                    ->build()
            )
            ->build();

        $this->assertFalse($query->isDistinct());
        $this->assertFalse(in_array('opportunities', $query->getLeftJoins()));
        $this->assertArrayHasKey('id=s', $query->getWhere()->getRaw());

        $accounts = $em->getRDBRepositoryByClass(Account::class)
            ->clone($query)
            ->find();

        $this->assertCount(1, $accounts);
        $this->assertEquals($account1->getId(), $accounts[0]->getId());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPhoneNumberSearch(): void
    {
        $metadata = $this->getMetadata();
        $metadata->set('entityDefs', Account::ENTITY_TYPE, [
            'collection' => [
                'textFilterFields' => [
                    Field::PHONE_NUMBER,
                ],
            ],
        ]);
        $metadata->save();

        $factory = $this->getInjectableFactory()->create(SelectBuilderFactory::class);


        $em = $this->getEntityManager();

        $em->createEntity(Account::ENTITY_TYPE, [
            Field::PHONE_NUMBER => '+15453535543'
        ]);

        //

        $query = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->withTextFilter('545-353-5543')
            ->build();

        $this->assertEquals(
            1,
            $em->getRDBRepositoryByClass(Account::class)
                ->clone($query)
                ->count()
        );

        //

        $query = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->withTextFilter('+1545-353-5543')
            ->build();

        $this->assertEquals(
            1,
            $em->getRDBRepositoryByClass(Account::class)
                ->clone($query)
                ->count()
        );

        //

        $query = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->withTextFilter('+545-353-5543')
            ->build();

        $this->assertEquals(
            0,
            $em->getRDBRepositoryByClass(Account::class)
                ->clone($query)
                ->count()
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testTextFilterForbiddenFields(): void
    {
        $ids = $this->initTextFilterAclData();

        //

        // Without restrictions, each record is found.
        $this->assertEqualsCanonicalizing(
            array_values($ids),
            $this->findOpportunityIdsByTextFilter('hello')
        );

        $this->createUser('tester', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
            Role::FIELD_FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Field::DESCRIPTION => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
                Account::ENTITY_TYPE => [
                    Field::NAME => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->authenticate('tester');

        $this->assertEqualsCanonicalizing(
            [$ids['byName'], $ids['byAccountDescription']],
            $this->findOpportunityIdsByTextFilter('hello')
        );

        //

        // No access to a foreign entity type.

        $this->createUser('tester-2', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
            ],
        ]);

        $this->authenticate('tester-2');

        $this->assertEqualsCanonicalizing(
            [$ids['byName'], $ids['byDescription']],
            $this->findOpportunityIdsByTextFilter('hello')
        );
    }

    /**
     * Each opportunity matches the 'hello' text filter through a single attribute only.
     *
     * @return array{
     *     byName: string,
     *     byDescription: string,
     *     byAccountName: string,
     *     byAccountDescription: string,
     * }
     */
    private function initTextFilterAclData(): array
    {
        $metadata = $this->getMetadata();

        $metadata->set('entityDefs', Opportunity::ENTITY_TYPE, [
            'collection' => [
                'textFilterFields' => [
                    'name',
                    'description',
                    'account.name',
                    'account.description',
                ],
            ],
        ]);
        $metadata->save();

        $em = $this->getEntityManager();

        $account1 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'hello account']);
        $account2 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'a2', 'description' => 'hello account']);

        return [
            'byName' => $em->createEntity(Opportunity::ENTITY_TYPE, [
                'name' => 'hello 1',
            ])->getId(),
            'byDescription' => $em->createEntity(Opportunity::ENTITY_TYPE, [
                'name' => 'o2',
                'description' => 'hello 2',
            ])->getId(),
            'byAccountName' => $em->createEntity(Opportunity::ENTITY_TYPE, [
                'name' => 'o3',
                'accountId' => $account1->getId(),
            ])->getId(),
            'byAccountDescription' => $em->createEntity(Opportunity::ENTITY_TYPE, [
                'name' => 'o4',
                'accountId' => $account2->getId(),
            ])->getId(),
        ];
    }

    /**
     * @return string[]
     * @noinspection PhpUnhandledExceptionInspection
     * @noinspection PhpSameParameterValueInspection
     */
    private function findOpportunityIdsByTextFilter(string $filter): array
    {
        $query = $this->getInjectableFactory()
            ->create(SelectBuilderFactory::class)
            ->create()
            ->from(Opportunity::ENTITY_TYPE)
            ->withTextFilter($filter)
            ->build();

        $collection = $this->getEntityManager()
            ->getRDBRepositoryByClass(Opportunity::class)
            ->clone($query)
            ->find();

        $ids = [];

        foreach ($collection as $it) {
            $ids[] = $it->getId();
        }

        return $ids;
    }

    protected function createUserEmailAddress(Container $container) : string
    {
        $userId = $container->getByClass(User::class)->getId();

        $em = $container->getByClass(EntityManager::class);

        $user = $em->getEntityById('User', $userId);

        $emailAddress = $em->createEntity('EmailAddress', [
            'name' => 'test@test.com',
        ]);

        $em
            ->getRDBRepository('User')
            ->getRelation($user, 'emailAddresses')
            ->relate($emailAddress);

        return $emailAddress->getId();
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPersonNameSingleTokenTextSearchContactAndLead(): void
    {
        $em = $this->getEntityManager();
        $factory = $this->getInjectableFactory()->create(SelectBuilderFactory::class);

        $c1 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice',
            'lastName' => 'Zephyr',
        ]);
        $c2 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => null,
            'lastName' => 'Zephyrson',
        ]);
        $c3 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => '',
            'lastName' => 'Zephempty',
        ]);
        $c4 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bob',
            'lastName' => 'Marley',
        ]);
        $c5 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Zephaniah',
            'lastName' => 'Connor',
        ]);

        // Single-token search: sargable sub-column LIKE predicates (no CONCAT) and full parity.
        $contactSingleQuery = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->withTextFilter('Zeph')
            ->build();

        $contactSingleSql = $em->getQueryComposer()->compose($contactSingleQuery);

        $this->assertStringNotContainsString('CONCAT(', $this->extractWhereSql($contactSingleSql));

        $contactSingleIds = $this->extractEntityIds(
            $em->getRDBRepositoryByClass(Contact::class)->clone($contactSingleQuery)->find()
        );
        $contactBaselineIds = $this->extractEntityIds(
            $em->getRDBRepositoryByClass(Contact::class)->where(['name*' => 'Zeph%'])->find()
        );

        $this->assertEqualsCanonicalizing(
            [$c1->getId(), $c2->getId(), $c3->getId(), $c5->getId()],
            $contactSingleIds
        );
        $this->assertEqualsCanonicalizing($contactBaselineIds, $contactSingleIds);
        $this->assertNotContains($c4->getId(), $contactSingleIds);

        // 2-token PersonName search: sargable sub-column LIKE predicates (no CONCAT) and full parity,
        // including PAD SPACE parity (trailing space in firstName must not match 'Alice Zephyr').
        $cTrailingSpace = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice ',
            'lastName' => 'Zephyr',
        ]);
        $cThreeWord = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice Marie',
            'lastName' => 'Zephyr',
        ]);

        $contactTwoTokenCases = [
            'Alice Zephyr' => [$c1->getId()],
            'Alice Zeph' => [$c1->getId()],
            'Zephyr Alice' => [$c1->getId(), $cTrailingSpace->getId(), $cThreeWord->getId()],
            'Alice Marie' => [$cThreeWord->getId()],
        ];

        foreach ($contactTwoTokenCases as $twoTokenFilter => $expectedIds) {
            $query = $factory->create()
                ->from(Contact::ENTITY_TYPE)
                ->withTextFilter($twoTokenFilter)
                ->build();

            $this->assertStringNotContainsString(
                'CONCAT(',
                $this->extractWhereSql($em->getQueryComposer()->compose($query)),
                "2-token filter '$twoTokenFilter' must not emit CONCAT."
            );

            $ids = $this->extractEntityIds(
                $em->getRDBRepositoryByClass(Contact::class)->clone($query)->find()
            );
            $baselineIds = $this->extractEntityIds(
                $em->getRDBRepositoryByClass(Contact::class)->where(['name*' => $twoTokenFilter . '%'])->find()
            );

            $this->assertEqualsCanonicalizing($expectedIds, $ids);
            $this->assertEqualsCanonicalizing($baselineIds, $ids);
        }

        // Multi-token (3+ words), double-space, wildcard `*`, and `_` fall back to PersonName CONCAT matching.
        $contactFallbackCases = [
            'Alice Marie Zephyr' => [$cThreeWord->getId()],
            'Alice  Zephyr' => [$cTrailingSpace->getId()],
            'A*Zephyr' => [$c1->getId(), $cTrailingSpace->getId(), $cThreeWord->getId()],
            'Alice_Zephyr' => [$c1->getId()],
        ];

        foreach ($contactFallbackCases as $fallbackFilter => $expectedIds) {
            $query = $factory->create()
                ->from(Contact::ENTITY_TYPE)
                ->withTextFilter($fallbackFilter)
                ->build();

            $this->assertStringContainsString(
                'CONCAT(',
                $this->extractWhereSql($em->getQueryComposer()->compose($query)),
                "Fallback filter '$fallbackFilter' must emit CONCAT."
            );

            $ids = $this->extractEntityIds(
                $em->getRDBRepositoryByClass(Contact::class)->clone($query)->find()
            );

            $this->assertEqualsCanonicalizing($expectedIds, $ids);
        }

        // Leading-space parity with empty-string firstName (`CONCAT('', ' ', 'Zephempty')`).
        $leadingSpaceQuery = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->withTextFilter(' Zeph')
            ->build();

        $this->assertStringContainsString(
            'CONCAT(',
            $this->extractWhereSql($em->getQueryComposer()->compose($leadingSpaceQuery))
        );

        $leadingSpaceIds = $this->extractEntityIds(
            $em->getRDBRepositoryByClass(Contact::class)->clone($leadingSpaceQuery)->find()
        );
        $leadingSpaceBaselineIds = $this->extractEntityIds(
            $em->getRDBRepositoryByClass(Contact::class)->where(['name*' => ' Zeph%'])->find()
        );

        $this->assertContains($c3->getId(), $leadingSpaceIds);
        $this->assertEqualsCanonicalizing($leadingSpaceBaselineIds, $leadingSpaceIds);

        // Lead search parity: personName + accountName + NULL/empty firstName.
        $l1 = $em->createEntity(Lead::ENTITY_TYPE, [
            'firstName' => 'Clara',
            'lastName' => 'Vance',
            'accountName' => 'Vanguard Corp',
        ]);
        $l2 = $em->createEntity(Lead::ENTITY_TYPE, [
            'firstName' => null,
            'lastName' => 'Vanderbilt',
            'accountName' => 'Other Co',
        ]);
        $l3 = $em->createEntity(Lead::ENTITY_TYPE, [
            'firstName' => '',
            'lastName' => 'Vandenberg',
            'accountName' => 'Other Co',
        ]);
        $l4 = $em->createEntity(Lead::ENTITY_TYPE, [
            'firstName' => 'Vanya',
            'lastName' => 'Petrov',
            'accountName' => 'Other Co',
        ]);
        $l5 = $em->createEntity(Lead::ENTITY_TYPE, [
            'firstName' => 'Derek',
            'lastName' => 'Miller',
            'accountName' => 'Vance Industries',
        ]);

        $leadSingleQuery = $factory->create()
            ->from(Lead::ENTITY_TYPE)
            ->withTextFilter('Van')
            ->build();

        $this->assertStringNotContainsString(
            'CONCAT(',
            $this->extractWhereSql($em->getQueryComposer()->compose($leadSingleQuery))
        );

        $leadVanIds = $this->extractEntityIds(
            $em->getRDBRepositoryByClass(Lead::class)->clone($leadSingleQuery)->find()
        );

        $this->assertEqualsCanonicalizing(
            [$l1->getId(), $l2->getId(), $l3->getId(), $l4->getId(), $l5->getId()],
            $leadVanIds
        );

        $leadVanceQuery = $factory->create()
            ->from(Lead::ENTITY_TYPE)
            ->withTextFilter('Vance')
            ->build();

        $this->assertStringNotContainsString(
            'CONCAT(',
            $this->extractWhereSql($em->getQueryComposer()->compose($leadVanceQuery))
        );

        $leadVanceIds = $this->extractEntityIds(
            $em->getRDBRepositoryByClass(Lead::class)->clone($leadVanceQuery)->find()
        );

        $this->assertEqualsCanonicalizing([$l1->getId(), $l5->getId()], $leadVanceIds);

        $leadTwoTokenCases = [
            'Clara Vance' => [$l1->getId()],
            'Vance Clara' => [$l1->getId()],
            'Vance Industries' => [$l5->getId()],
        ];

        foreach ($leadTwoTokenCases as $leadTwoTokenFilter => $expectedIds) {
            $query = $factory->create()
                ->from(Lead::ENTITY_TYPE)
                ->withTextFilter($leadTwoTokenFilter)
                ->build();

            $this->assertStringNotContainsString(
                'CONCAT(',
                $this->extractWhereSql($em->getQueryComposer()->compose($query)),
                "Lead 2-token filter '$leadTwoTokenFilter' must not emit CONCAT."
            );

            $ids = $this->extractEntityIds(
                $em->getRDBRepositoryByClass(Lead::class)->clone($query)->find()
            );

            $this->assertEqualsCanonicalizing($expectedIds, $ids);
        }

        $leadFallbackCases = [
            'C*Vance' => [$l1->getId()],
            'Clara_Vance' => [$l1->getId()],
            'Clara  Vance' => [],
        ];

        foreach ($leadFallbackCases as $leadFallbackFilter => $expectedIds) {
            $query = $factory->create()
                ->from(Lead::ENTITY_TYPE)
                ->withTextFilter($leadFallbackFilter)
                ->build();

            $this->assertStringContainsString(
                'CONCAT(',
                $this->extractWhereSql($em->getQueryComposer()->compose($query)),
                "Lead fallback filter '$leadFallbackFilter' must emit CONCAT."
            );

            $ids = $this->extractEntityIds(
                $em->getRDBRepositoryByClass(Lead::class)->clone($query)->find()
            );

            $this->assertEqualsCanonicalizing($expectedIds, $ids);
        }
    }

    public function testAdditiveCrmEntityDefsIndexes(): void
    {
        $defs = $this->getEntityManager()->getDefs();

        $taskDefs = $defs->getEntity(Task::ENTITY_TYPE);
        $this->assertFalse($taskDefs->hasIndex('createdAt'));
        $this->assertFalse($taskDefs->hasIndex('createdAtId'));
        $this->assertTrue($taskDefs->hasIndex('deletedCreatedAtId'));
        $this->assertSame(['deleted', 'createdAt', 'id'], $taskDefs->getIndex('deletedCreatedAtId')->getColumnList());
        $this->assertFalse($taskDefs->getIndex('deletedCreatedAtId')->isUnique());

        $contactDefs = $defs->getEntity(Contact::ENTITY_TYPE);
        $this->assertTrue($contactDefs->hasIndex('lastName'));
        $this->assertSame(['deleted', 'lastName'], $contactDefs->getIndex('lastName')->getColumnList());
        $this->assertFalse($contactDefs->getIndex('lastName')->isUnique());

        $leadDefs = $defs->getEntity(Lead::ENTITY_TYPE);
        $this->assertTrue($leadDefs->hasIndex('lastName'));
        $this->assertSame(['deleted', 'lastName'], $leadDefs->getIndex('lastName')->getColumnList());
        $this->assertFalse($leadDefs->getIndex('lastName')->isUnique());

        $this->assertTrue($leadDefs->hasIndex('accountName'));
        $this->assertSame(['deleted', 'accountName'], $leadDefs->getIndex('accountName')->getColumnList());
        $this->assertFalse($leadDefs->getIndex('accountName')->isUnique());

        $opportunityDefs = $defs->getEntity(Opportunity::ENTITY_TYPE);
        $this->assertTrue($opportunityDefs->hasIndex('name'));
        $this->assertSame(['deleted', 'name'], $opportunityDefs->getIndex('name')->getColumnList());
        $this->assertFalse($opportunityDefs->getIndex('name')->isUnique());
    }

    public function testTextFilterPreResolvesEmailAndPhoneSubqueries(): void
    {
        $em = $this->getEntityManager();
        $factory = $this->getInjectableFactory()->create(SelectBuilderFactory::class);

        $cName = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Zircon',
            'lastName' => 'Alpha',
            'emailAddress' => 'unrelated1@example.org',
            'phoneNumber' => '+15550101001',
        ]);

        $cEmail = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Other',
            'lastName' => 'Person',
            'emailAddress' => 'zircon.match@example.org',
            'phoneNumber' => '+15550101002',
        ]);

        $cPhone = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Phone',
            'lastName' => 'Match',
            'emailAddress' => 'phoneonly@example.org',
            'phoneNumber' => '+15559876543',
        ]);

        $cDeleted = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Deleted',
            'lastName' => 'User',
            'emailAddress' => 'zircon.deleted@example.org',
        ]);
        $em->removeEntity($cDeleted);

        $aName = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Quartz Corp',
            'emailAddress' => 'info@unrelated.org',
        ]);

        // 1) 0 email matches on Account -> outer WHERE omits entity_email_address subquery completely.
        $accQuery = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->withTextFilter('Quartz')
            ->build();
        $accWhereSql = $this->extractWhereSql($em->getQueryComposer()->compose($accQuery));

        $this->assertStringNotContainsString('entity_email_address', $accWhereSql);
        $this->assertSame(
            [$aName->getId()],
            $this->extractEntityIds($em->getRDBRepositoryByClass(Account::class)->clone($accQuery)->find()),
        );

        // 2) Email + name matches on Contact -> outer WHERE uses scalar id IN (...) without subquery, excludes deleted.
        $contactEmailQuery = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->withTextFilter('Zircon')
            ->build();
        $contactEmailWhereSql = $this->extractWhereSql($em->getQueryComposer()->compose($contactEmailQuery));

        $this->assertStringNotContainsString('entity_email_address', $contactEmailWhereSql);
        $this->assertStringContainsString($cEmail->getId(), $contactEmailWhereSql);
        $this->assertEqualsCanonicalizing(
            [$cName->getId(), $cEmail->getId()],
            $this->extractEntityIds($em->getRDBRepositoryByClass(Contact::class)->clone($contactEmailQuery)->find()),
        );

        // 3) Numeric phone prefix match on Contact -> outer WHERE uses scalar id IN (...) without entity_phone_number subquery.
        $contactPhoneQuery = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->withTextFilter('15559876')
            ->build();
        $contactPhoneWhereSql = $this->extractWhereSql($em->getQueryComposer()->compose($contactPhoneQuery));

        $this->assertStringNotContainsString('entity_phone_number', $contactPhoneWhereSql);
        $this->assertStringContainsString($cPhone->getId(), $contactPhoneWhereSql);
        $this->assertSame(
            [$cPhone->getId()],
            $this->extractEntityIds($em->getRDBRepositoryByClass(Contact::class)->clone($contactPhoneQuery)->find()),
        );
    }

    private function extractWhereSql(string $sql): string
    {
        $parts = explode(' WHERE ', $sql, 2);

        $this->assertCount(2, $parts, 'Expected WHERE clause in SQL.');

        return $parts[1];
    }

    /**
     * @param iterable<\Espo\ORM\Entity> $collection
     * @return string[]
     */
    private function extractEntityIds(iterable $collection): array
    {
        $ids = [];

        foreach ($collection as $entity) {
            $ids[] = $entity->getId();
        }

        return $ids;
    }
}
