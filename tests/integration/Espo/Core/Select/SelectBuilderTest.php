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

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Acl\Table;
use Espo\Core\Application;
use Espo\Core\Container;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Classes\Select\Email\AdditionalAppliers\Main as EmailAdditionalApplier;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Data\Date as WhereDateData;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Select\Where\ItemBuilder;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Entities\Email;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Meeting;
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
    public function testNonUtcAllDayMeetingDateOnlyTaskAndNestedDateWhereItem(): void
    {
        $utcTz = new DateTimeZone('UTC');
        $selectedTz = null;
        $localToday = null;
        $utcToday = null;

        // Pick a timezone whose local calendar date strictly differs from UTC right now
        // (Pacific/Kiritimati UTC+14 and Pacific/Midway UTC-11 are 25 hours apart, so at least one
        // is always on a different calendar date than UTC at every instant of the day).
        $nowUtc = new DateTimeImmutable('now', $utcTz);
        $utcToday = $nowUtc->format('Y-m-d');

        foreach (['Pacific/Kiritimati', 'Pacific/Midway'] as $candidate) {
            $candidateDate = $nowUtc->setTimezone(new DateTimeZone($candidate))->format('Y-m-d');
            if ($candidateDate !== $utcToday) {
                $selectedTz = $candidate;
                $localToday = $candidateDate;
                break;
            }
        }

        $this->assertNotNull($selectedTz);
        $this->assertNotNull($localToday);
        $this->assertNotNull($utcToday);
        $this->assertNotSame($utcToday, $localToday);

        $em = $this->getEntityManager();

        $user = $this->createUser('tz_overseas_user', [
            'data' => [
                Meeting::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Task::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Opportunity::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
            ],
        ]);

        /** @var Preferences $prefs */
        $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        $prefs->set('timeZone', $selectedTz);
        $em->saveEntity($prefs);

        // 1. All-day Meetings: one on local user's today, one on UTC's today.
        $meetingLocal = $em->createEntity(Meeting::ENTITY_TYPE, [
            Field::NAME => 'AllDay Local Today',
            'isAllDay' => true,
            'dateStartDate' => $localToday,
            'dateEndDate' => $localToday,
        ]);
        $meetingUtc = $em->createEntity(Meeting::ENTITY_TYPE, [
            Field::NAME => 'AllDay UTC Today',
            'isAllDay' => true,
            'dateStartDate' => $utcToday,
            'dateEndDate' => $utcToday,
        ]);

        // 2. Date-only Tasks: one due on local user's today, one due on UTC's today.
        $taskLocal = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'DateOnly Task Local Today',
            'dateStartDate' => $localToday,
            'dateEndDate' => $localToday,
            'status' => Task::STATUS_NOT_STARTED,
        ]);
        $taskUtc = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'DateOnly Task UTC Today',
            'dateStartDate' => $utcToday,
            'dateEndDate' => $utcToday,
            'status' => Task::STATUS_NOT_STARTED,
        ]);

        // 3. Opportunities with pure date field closeDate.
        $oppLocal = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Opp Local Today',
            'closeDate' => $localToday,
        ]);
        $oppUtc = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Opp UTC Today',
            'closeDate' => $utcToday,
        ]);

        $this->authenticate('tz_overseas_user');

        $serviceContainer = $this->getContainer()->getByClass(ServiceContainer::class);

        // Check Meeting primary filter 'todays' (uses Meeting\Where\DateTimeItemTransformer).
        $meetingResult = $serviceContainer->getByClass(Meeting::class)->find(
            SearchParams::create()
                ->withPrimaryFilter('todays')
                ->withWhere(WhereItem::fromRaw([
                    'type' => Type::IN,
                    'attribute' => 'id',
                    'value' => [$meetingLocal->getId(), $meetingUtc->getId()],
                ]))
        );
        $meetingIds = array_map(
            static fn ($e): string => $e->getId(),
            iterator_to_array($meetingResult->getCollection())
        );
        $this->assertSame(
            [$meetingLocal->getId()],
            $meetingIds,
            "All-day Meeting 'todays' filter must use user timezone '$selectedTz' ($localToday), not UTC ($utcToday)."
        );

        // Check Task primary filter 'todays' (Task also uses Meeting\Where\DateTimeItemTransformer).
        $taskResult = $serviceContainer->getByClass(Task::class)->find(
            SearchParams::create()
                ->withPrimaryFilter('todays')
                ->withWhere(WhereItem::fromRaw([
                    'type' => Type::IN,
                    'attribute' => 'id',
                    'value' => [$taskLocal->getId(), $taskUtc->getId()],
                ]))
        );
        $taskIds = array_map(
            static fn ($e): string => $e->getId(),
            iterator_to_array($taskResult->getCollection())
        );
        $this->assertSame(
            [$taskLocal->getId()],
            $taskIds,
            "Date-only Task 'todays' filter must use user timezone '$selectedTz' ($localToday), not UTC ($utcToday)."
        );

        // Check pure date field Opportunity.closeDate nested inside ItemBuilder::setItemList()
        // (exercises Item::getRaw() -> Item::fromRaw() round-trip for Data\Date).
        $dateTodayItem = ItemBuilder::create()
            ->setType(Type::TODAY)
            ->setAttribute('closeDate')
            ->setData(WhereDateData::create()->withTimeZone($selectedTz))
            ->build();

        $idInItem = ItemBuilder::create()
            ->setType(Type::IN)
            ->setAttribute('id')
            ->setValue([$oppLocal->getId(), $oppUtc->getId()])
            ->build();

        $nestedWhere = ItemBuilder::create()
            ->setType(Type::AND)
            ->setItemList([$dateTodayItem, $idInItem])
            ->build();

        $oppResult = $serviceContainer->getByClass(Opportunity::class)->find(
            SearchParams::create()->withWhere($nestedWhere)
        );
        $oppIds = array_map(
            static fn ($e): string => $e->getId(),
            iterator_to_array($oppResult->getCollection())
        );
        $this->assertSame(
            [$oppLocal->getId()],
            $oppIds,
            "Nested Data\\Date WhereItem must preserve 'date' => true and timeZone '$selectedTz' across getRaw()/fromRaw()."
        );
    }
}
