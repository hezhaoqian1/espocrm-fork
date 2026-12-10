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

namespace tests\unit\Espo\Tools\Stream\RecordService;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\FieldUtil;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\Tools\Stream\RecordService\NoteHelper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class NoteHelperTest extends TestCase
{
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var FieldUtil&MockObject */
    private FieldUtil $fieldUtil;
    /** @var User&MockObject */
    private User $defaultUser;
    /** @var UserAclManagerProvider&MockObject */
    private UserAclManagerProvider $userAclManagerProvider;
    /** @var SelectBuilderFactory&MockObject */
    private SelectBuilderFactory $selectBuilderFactory;
    private NoteHelper $noteHelper;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->fieldUtil = $this->createMock(FieldUtil::class);
        $this->defaultUser = $this->createMock(User::class);
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $this->noteHelper = new NoteHelper(
            $this->entityManager,
            $this->fieldUtil,
            $this->defaultUser,
            $this->userAclManagerProvider,
            $this->selectBuilderFactory,
        );
    }

    public function testAllowedNamesPopulated(): void
    {
        $was = (object) [
            'contactsIds' => ['c1', 'c2'],
            'contactsNames' => (object) ['c1' => 'Stale 1', 'c2' => 'Stale 2'],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

        $this->fieldUtil->method('getFieldType')
            ->with('Opportunity', 'contacts')
            ->willReturn(FieldType::LINK_MULTIPLE);

        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkField')
            ->with($this->defaultUser, 'Opportunity', 'contacts')
            ->willReturn(true);
        $aclManager->expects($this->once())
            ->method('checkLink')
            ->with($this->defaultUser, 'Opportunity', 'contacts')
            ->willReturn(true);
        $aclManager->expects($this->once())
            ->method('tryCheck')
            ->with($this->defaultUser, 'Contact', Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->expects($this->once())
            ->method('getScopeForbiddenAttributeList')
            ->with($this->defaultUser, 'Contact')
            ->willReturn([]);

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($this->defaultUser)
            ->willReturn($aclManager);

        $this->mockAclQuery(
            'Contact',
            $this->defaultUser,
            ['c1', 'c2'],
            [
                $this->createRecordEntity('c1', 'Alice Smith'),
                $this->createRecordEntity('c2', 'Bob Jones'),
            ]
        );

        $this->noteHelper->prepare($note);

        $this->assertEquals(
            (object) ['c1' => 'Alice Smith', 'c2' => 'Bob Jones'],
            $data->attributes->was->contactsNames
        );
    }

    public function testReadNoClearsStaleNamesWithoutQuery(): void
    {
        $was = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Secret Contact'],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('checkLink')->willReturn(true);
        $aclManager->expects($this->once())
            ->method('tryCheck')
            ->with($this->defaultUser, 'Contact', Table::ACTION_READ)
            ->willReturn(false);

        $this->userAclManagerProvider->method('get')->willReturn($aclManager);
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->noteHelper->prepare($note);

        $this->assertEquals((object) [], $data->attributes->was->contactsNames);
    }

    public function testRowLevelReadOwnReturnsPartialNamesAndClearsStale(): void
    {
        $was = (object) [
            'contactsIds' => ['c-own', 'c-other'],
            'contactsNames' => (object) [
                'c-own' => 'Old Own Name',
                'c-other' => 'Secret Other Name',
            ],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('checkLink')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->userAclManagerProvider->method('get')->willReturn($aclManager);

        $this->mockAclQuery(
            'Contact',
            $this->defaultUser,
            ['c-own', 'c-other'],
            [
                $this->createRecordEntity('c-own', 'Own Contact'),
            ]
        );

        $this->noteHelper->prepare($note);

        $this->assertEquals((object) ['c-own' => 'Own Contact'], $data->attributes->was->contactsNames);
        $this->assertFalse(property_exists($data->attributes->was->contactsNames, 'c-other'));
    }

    public function testForbiddenForeignNameAttributeClearsStaleNames(): void
    {
        $was = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Hidden Name'],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('checkLink')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->expects($this->once())
            ->method('getScopeForbiddenAttributeList')
            ->with($this->defaultUser, 'Contact')
            ->willReturn([Field::NAME, 'firstName', 'lastName']);

        $this->userAclManagerProvider->method('get')->willReturn($aclManager);
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->noteHelper->prepare($note);

        $this->assertEquals((object) [], $data->attributes->was->contactsNames);
    }

    public function testForbiddenParentFieldClearsStaleNames(): void
    {
        $was = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Stale Name'],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkField')
            ->with($this->defaultUser, 'Opportunity', 'contacts')
            ->willReturn(false);
        $aclManager->expects($this->never())->method('tryCheck');

        $this->userAclManagerProvider->method('get')->willReturn($aclManager);
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->noteHelper->prepare($note);

        $this->assertEquals((object) [], $data->attributes->was->contactsNames);
    }

    public function testPortalUserUsesUserAclManagerProviderAndExplicitUser(): void
    {
        $portalUser = $this->createMock(User::class);

        $was = (object) [
            'contactsIds' => ['c-portal', 'c-other'],
            'contactsNames' => (object) ['c-other' => 'Leaked Secret'],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('Case', 'case1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Case', 'contacts', 'Contact');

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->expects($this->once())
            ->method('checkField')
            ->with($portalUser, 'Case', 'contacts')
            ->willReturn(true);
        $portalAclManager->expects($this->once())
            ->method('checkLink')
            ->with($portalUser, 'Case', 'contacts')
            ->willReturn(true);
        $portalAclManager->expects($this->once())
            ->method('tryCheck')
            ->with($portalUser, 'Contact', Table::ACTION_READ)
            ->willReturn(true);
        $portalAclManager->expects($this->once())
            ->method('getScopeForbiddenAttributeList')
            ->with($portalUser, 'Contact')
            ->willReturn([]);

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($portalUser)
            ->willReturn($portalAclManager);

        $this->mockAclQuery(
            'Contact',
            $portalUser,
            ['c-portal', 'c-other'],
            [
                $this->createRecordEntity('c-portal', 'Portal Contact'),
            ]
        );

        $this->noteHelper->prepare($note, $portalUser);

        $this->assertEquals((object) ['c-portal' => 'Portal Contact'], $data->attributes->was->contactsNames);
    }

    public function testNotAvailableFailsClosedAndClearsStaleNames(): void
    {
        $portalUser = $this->createMock(User::class);

        $was = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Stale Secret'],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('Case', 'case1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Case', 'contacts', 'Contact');

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($portalUser)
            ->willThrowException(new NotAvailable('No portal.'));

        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->noteHelper->prepare($note, $portalUser);

        $this->assertEquals((object) [], $data->attributes->was->contactsNames);
    }

    public function testSelectBuilderForbiddenAndBadRequestFailClosed(): void
    {
        foreach ([new Forbidden(), new BadRequest()] as $exception) {
            $this->setUp();

            $was = (object) [
                'contactsIds' => ['c1'],
                'contactsNames' => (object) ['c1' => 'Stale Secret'],
            ];
            $data = $this->createUpdateNoteData(['contacts'], $was);
            $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

            $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
            $this->mockMetadata('Opportunity', 'contacts', 'Contact');

            $aclManager = $this->createMock(AclManager::class);
            $aclManager->method('checkField')->willReturn(true);
            $aclManager->method('checkLink')->willReturn(true);
            $aclManager->method('tryCheck')->willReturn(true);
            $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
            $this->userAclManagerProvider->method('get')->willReturn($aclManager);

            $selectBuilder = $this->createMock(SelectBuilder::class);
            $selectBuilder->method('from')->with('Contact')->willReturnSelf();
            $selectBuilder->method('forUser')->with($this->defaultUser)->willReturnSelf();
            $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
            $selectBuilder->expects($this->once())
                ->method('buildQueryBuilder')
                ->willThrowException($exception);

            $this->selectBuilderFactory->expects($this->once())
                ->method('create')
                ->willReturn($selectBuilder);
            $this->entityManager->expects($this->never())->method('getRDBRepository');

            $this->noteHelper->prepare($note);

            $this->assertEquals((object) [], $data->attributes->was->contactsNames);
        }
    }

    public function testEmptyAndMalformedIdsClearStaleNames(): void
    {
        $cases = [
            [],
            ['', null, 123, []],
            'not-an-array',
            null,
        ];

        foreach ($cases as $ids) {
            $this->setUp();

            $was = (object) [
                'contactsIds' => $ids,
                'contactsNames' => (object) ['c1' => 'Stale Secret'],
            ];
            $data = $this->createUpdateNoteData(['contacts'], $was);
            $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

            $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);

            if (is_array($ids)) {
                $this->mockMetadata('Opportunity', 'contacts', 'Contact');

                $aclManager = $this->createMock(AclManager::class);
                $aclManager->method('checkField')->willReturn(true);
                $aclManager->method('checkLink')->willReturn(true);
                $aclManager->method('tryCheck')->willReturn(true);
                $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
                $this->userAclManagerProvider->method('get')->willReturn($aclManager);
            }

            $this->selectBuilderFactory->expects($this->never())->method('create');
            $this->entityManager->expects($this->never())->method('getRDBRepository');

            $this->noteHelper->prepare($note);

            $this->assertEquals((object) [], $data->attributes->was->contactsNames);
        }
    }

    public function testNonArrayIdsWithoutExistingNamesPropertyReturnsCleanly(): void
    {
        $was = (object) [
            'contactsIds' => null,
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->noteHelper->prepare($note);

        $this->assertFalse(property_exists($data->attributes->was, 'contactsNames'));
    }

    public function testMissingMetadataClearsStaleNames(): void
    {
        // 1. Missing parent entity in defs.
        $was = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Stale'],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('UnknownEntity', 'id1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->with('UnknownEntity')->willReturn(false);
        $this->entityManager->method('getDefs')->willReturn($defs);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $this->noteHelper->prepare($note);

        $this->assertEquals((object) [], $data->attributes->was->contactsNames);

        // 2. Missing repository for foreign entity.
        $this->setUp();

        $was = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Stale'],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact', hasRepository: false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())->method('checkField')->willReturn(true);
        $aclManager->expects($this->once())->method('checkLink')->willReturn(true);
        $aclManager->expects($this->never())->method('tryCheck');
        $this->userAclManagerProvider->method('get')->willReturn($aclManager);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $this->noteHelper->prepare($note);

        $this->assertEquals((object) [], $data->attributes->was->contactsNames);

        // 3. Foreign entity missing `name` attribute.
        $this->setUp();

        $was = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Stale'],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact', hasNameAttribute: false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())->method('checkField')->willReturn(true);
        $aclManager->expects($this->once())->method('checkLink')->willReturn(true);
        $aclManager->expects($this->never())->method('tryCheck');
        $this->userAclManagerProvider->method('get')->willReturn($aclManager);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $this->noteHelper->prepare($note);

        $this->assertEquals((object) [], $data->attributes->was->contactsNames);

        // 4. Non-RDB repository fails closed without throwing RuntimeException.
        $this->setUp();

        $was = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Stale'],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was);
        $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact', isRdbRepository: false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())->method('checkField')->willReturn(true);
        $aclManager->expects($this->once())->method('checkLink')->willReturn(true);
        $aclManager->expects($this->never())->method('tryCheck');
        $this->userAclManagerProvider->method('get')->willReturn($aclManager);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $this->noteHelper->prepare($note);

        $this->assertEquals((object) [], $data->attributes->was->contactsNames);
    }

    public function testForbiddenParentLinkClearsStaleWasAndBecameNames(): void
    {
        $was = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Stale Was'],
        ];
        $became = (object) [
            'contactsIds' => ['c2'],
            'contactsNames' => (object) ['c2' => 'Stale Became'],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was, $became);
        $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->expects($this->once())
            ->method('checkLink')
            ->with($this->defaultUser, 'Opportunity', 'contacts')
            ->willReturn(false);
        $aclManager->expects($this->never())->method('tryCheck');

        $this->userAclManagerProvider->method('get')->willReturn($aclManager);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $this->noteHelper->prepare($note);

        $this->assertEquals((object) [], $data->attributes->was->contactsNames);
        $this->assertEquals((object) [], $data->attributes->became->contactsNames);
    }

    public function testBecameNamesFilteredWhenWasIsNullAndMissingParentIdStillScrubs(): void
    {
        $became = (object) [
            'contactsIds' => ['c-own', 'c-secret'],
            'contactsNames' => (object) [
                'c-own' => 'Stale Own',
                'c-secret' => 'Leaked Secret',
            ],
        ];
        $data = (object) [
            'fields' => ['contacts'],
            'attributes' => (object) [
                'was' => null,
                'became' => $became,
            ],
        ];
        $note = $this->createUpdateNote('Opportunity', null, $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('checkLink')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->userAclManagerProvider->method('get')->willReturn($aclManager);

        $this->mockAclQuery(
            'Contact',
            $this->defaultUser,
            ['c-own', 'c-secret'],
            [
                $this->createRecordEntity('c-own', 'Own Contact'),
            ]
        );

        $this->noteHelper->prepare($note);

        $this->assertEquals((object) ['c-own' => 'Own Contact'], $data->attributes->became->contactsNames);
        $this->assertFalse(property_exists($data->attributes->became->contactsNames, 'c-secret'));
    }

    public function testDistinctWasAndBecameIdsBatchedInSingleQueryWithoutCrossContamination(): void
    {
        $was = (object) [
            'contactsIds' => ['c1', 'c2'],
            'contactsNames' => (object) [
                'c1' => 'Stale 1',
                'c2' => 'Stale 2',
                'c-extra' => 'Stale Leak',
            ],
        ];
        $became = (object) [
            'contactsIds' => ['c2', 'c3'],
            'contactsNames' => (object) [
                'c2' => 'Stale 2',
                'c3' => 'Stale 3',
            ],
        ];
        $data = $this->createUpdateNoteData(['contacts'], $was, $became);
        $note = $this->createUpdateNote('Opportunity', 'opp1', $data);

        $this->fieldUtil->method('getFieldType')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('checkLink')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->userAclManagerProvider->method('get')->willReturn($aclManager);

        // Single batched query over deduplicated union ['c1', 'c2', 'c3']; c2 denied by ACL.
        $this->mockAclQuery(
            'Contact',
            $this->defaultUser,
            ['c1', 'c2', 'c3'],
            [
                $this->createRecordEntity('c1', 'Fresh Name 1'),
                $this->createRecordEntity('c3', 'Fresh Name 3'),
            ]
        );

        $this->noteHelper->prepare($note);

        $this->assertEquals((object) ['c1' => 'Fresh Name 1'], $data->attributes->was->contactsNames);
        $this->assertFalse(property_exists($data->attributes->was->contactsNames, 'c2'));
        $this->assertFalse(property_exists($data->attributes->was->contactsNames, 'c3'));
        $this->assertFalse(property_exists($data->attributes->was->contactsNames, 'c-extra'));

        $this->assertEquals((object) ['c3' => 'Fresh Name 3'], $data->attributes->became->contactsNames);
        $this->assertFalse(property_exists($data->attributes->became->contactsNames, 'c1'));
        $this->assertFalse(property_exists($data->attributes->became->contactsNames, 'c2'));
    }

    /**
     * @param string[] $fields
     */
    private function createUpdateNoteData(array $fields, stdClass $was, ?stdClass $became = null): stdClass
    {
        return (object) [
            'fields' => $fields,
            'attributes' => (object) [
                'was' => $was,
                'became' => $became ?? (object) [],
            ],
        ];
    }

    private function createUpdateNote(string $parentType, ?string $parentId, stdClass $data): Note
    {
        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn(Note::TYPE_UPDATE);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getData')->willReturn($data);
        $note->expects($this->atLeastOnce())->method('setData')->with($data);

        return $note;
    }

    private function mockMetadata(
        string $entityType,
        string $field,
        ?string $foreignEntityType,
        bool $hasForeignEntity = true,
        bool $hasRepository = true,
        bool $hasNameAttribute = true,
        bool $isRdbRepository = true,
    ): void {
        $relationDefs = $this->createMock(RelationDefs::class);
        $relationDefs->method('tryGetForeignEntityType')->willReturn($foreignEntityType);

        $parentEntityDefs = $this->createMock(EntityDefs::class);
        $parentEntityDefs->method('tryGetRelation')->with($field)->willReturn($relationDefs);

        $foreignEntityDefs = $this->createMock(EntityDefs::class);
        $foreignEntityDefs->method('hasAttribute')->with(Field::NAME)->willReturn($hasNameAttribute);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static function (string $name) use ($entityType, $foreignEntityType, $hasForeignEntity): bool {
                if ($name === $entityType) {
                    return true;
                }

                if ($foreignEntityType !== null && $name === $foreignEntityType) {
                    return $hasForeignEntity;
                }

                return false;
            }
        );
        $defs->method('getEntity')->willReturnCallback(
            static function (string $name) use ($entityType, $parentEntityDefs, $foreignEntityDefs): EntityDefs {
                return $name === $entityType ? $parentEntityDefs : $foreignEntityDefs;
            }
        );

        $this->entityManager->method('getDefs')->willReturn($defs);
        if (!$hasRepository) {
            $this->entityManager->expects($this->once())->method('hasRepository')->with($foreignEntityType)->willReturn(false);
            $this->entityManager->expects($this->never())->method('getRepository');
        } else {
            $this->entityManager->method('hasRepository')->willReturn(true);
            $this->entityManager->method('getRepository')->willReturn(
                $isRdbRepository ?
                    $this->createMock(RDBRepository::class) :
                    $this->createMock(Repository::class)
            );
        }
    }

    /**
     * @param string[] $expectedIds
     * @param Entity[] $entities
     */
    private function mockAclQuery(
        string $foreignEntityType,
        User $user,
        array $expectedIds,
        array $entities,
    ): void {
        $queryBuilder = OrmSelectBuilder::create()->from($foreignEntityType);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('from')
            ->with($foreignEntityType)
            ->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('forUser')
            ->with($user)
            ->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('withAccessControlFilter')
            ->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('buildQueryBuilder')
            ->willReturn($queryBuilder);

        $this->selectBuilderFactory->expects($this->once())
            ->method('create')
            ->willReturn($selectBuilder);

        $collection = new EntityCollection($entities, $foreignEntityType);

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn($collection);

        $repository = $this->createMock(RDBRepository::class);
        $repository->expects($this->once())
            ->method('clone')
            ->with($this->callback(
                static function (Select $query) use ($foreignEntityType, $expectedIds): bool {
                    $raw = $query->getRaw();

                    return ($raw['from'] ?? null) === $foreignEntityType &&
                        ($raw['select'] ?? null) === [Attribute::ID, Field::NAME] &&
                        ($raw['whereClause'][Attribute::ID] ?? null) === $expectedIds;
                }
            ))
            ->willReturn($rdbSelectBuilder);

        $this->entityManager->expects($this->once())
            ->method('getRDBRepository')
            ->with($foreignEntityType)
            ->willReturn($repository);
    }

    private function createRecordEntity(string $id, string $name): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn($id);
        $entity->method('get')->with(Field::NAME)->willReturn($name);

        return $entity;
    }
}
