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

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Converter\Params as WhereConverterParams;
use Espo\Core\Select\Where\ConverterFactory as WhereConverterFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Type;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\DocumentFolder;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use tests\integration\Core\BaseTestCase;

class Bug45ForeignJoinAclTest extends BaseTestCase
{
    private function createSelectBuilderFactory(): SelectBuilderFactory
    {
        return $this->getInjectableFactory()->create(SelectBuilderFactory::class);
    }

    /**
     * @param array<string, mixed> $aclData
     */
    private function authenticateRegularUser(string $userName, array $aclData): User
    {
        $this->createUser($userName, ['data' => $aclData]);
        $this->authenticate($userName);

        return $this->getContainer()->getByClass(User::class);
    }

    /**
     * @return string[]
     */
    private function fetchIds(string $entityType, \Espo\ORM\Query\Select $query): array
    {
        $collection = $this->getEntityManager()
            ->getRDBRepository($entityType)
            ->clone($query)
            ->find();

        $ids = [];

        foreach ($collection as $entity) {
            $ids[] = $entity->getId();
        }

        sort($ids);

        return $ids;
    }

    public function testDottedForeignWhereOrderCollisionAnd3vlNullSafety(): void
    {
        $otherUser = $this->createUser('bug45_other_1', []);
        $tester = $this->authenticateRegularUser('bug45_tester_1', [
            'Contact' => ['read' => 'all'],
            'Account' => ['read' => 'own'],
        ]);

        $em = $this->getEntityManager();

        $ownAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'OwnVisibleCorp',
            'assignedUserId' => $tester->getId(),
        ]);
        $secretAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'SecretHiddenCorp',
            'assignedUserId' => $otherUser->getId(),
        ]);

        $cOwn = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'OwnContact',
            'accountId' => $ownAccount->getId(),
        ]);
        $cSecret = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'SecretContact',
            'accountId' => $secretAccount->getId(),
        ]);
        $cNone = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'UnlinkedContact',
        ]);

        $factory = $this->createSelectBuilderFactory();

        // 1. Dotted BELONGS_TO equals on unreadable Account -> must return 0 rows.
        $qDottedSecret = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => 'account.name',
                'value' => 'SecretHiddenCorp',
            ]))
            ->build();
        $this->assertSame([], $this->fetchIds(Contact::ENTITY_TYPE, $qDottedSecret));

        // 2. AttributeType::FOREIGN (accountName) equals on unreadable Account -> must return 0 rows.
        $qForeignSecret = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => 'accountName',
                'value' => 'SecretHiddenCorp',
            ]))
            ->build();
        $this->assertSame([], $this->fetchIds(Contact::ENTITY_TYPE, $qForeignSecret));

        // 2b. R1 #1 [CRITICAL]: Whitespace-padded foreign attribute (' accountName') MUST NOT bypass ACL!
        $qPaddedForeign = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => ' accountName',
                'value' => 'SecretHiddenCorp',
            ]))
            ->build();
        $this->assertSame([], $this->fetchIds(Contact::ENTITY_TYPE, $qPaddedForeign));

        // 3. Positive control: readable Account still matches.
        $qDottedOwn = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => 'account.name',
                'value' => 'OwnVisibleCorp',
            ]))
            ->build();
        $this->assertSame([$cOwn->getId()], $this->fetchIds(Contact::ENTITY_TYPE, $qDottedOwn));

        // 4. 3VL NULL safety: notEquals 'OtherUnrelatedCorp' MUST treat cSecret identically to unlinked cNone
        //    (BEFORE fix: cSecret matched because 'SecretHiddenCorp' <> 'OtherUnrelatedCorp', leaking secret value).
        $qNotEquals = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::NOT_EQUALS,
                'attribute' => 'account.name',
                'value' => 'OtherUnrelatedCorp',
            ]))
            ->build();
        $notEqualsIds = $this->fetchIds(Contact::ENTITY_TYPE, $qNotEquals);
        $this->assertContains($cOwn->getId(), $notEqualsIds);
        $this->assertNotContains($cSecret->getId(), $notEqualsIds);
        $this->assertNotContains($cNone->getId(), $notEqualsIds);

        // 5. isNull on account.name treats cSecret identically to unlinked cNone.
        $qIsNull = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::IS_NULL,
                'attribute' => 'account.name',
            ]))
            ->build();
        $isNullIds = $this->fetchIds(Contact::ENTITY_TYPE, $qIsNull);
        $this->assertContains($cSecret->getId(), $isNullIds);
        $this->assertContains($cNone->getId(), $isNullIds);
        $this->assertNotContains($cOwn->getId(), $isNullIds);

        // 6. orderBy=accountName combined with where=accountName='SecretHiddenCorp' -> 0 rows & no duplicate alias SQL error.
        $qOrderAndWhere = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withSearchParams(SearchParams::fromRaw([
                'orderBy' => 'accountName',
                'where' => [
                    [
                        'type' => Type::EQUALS,
                        'attribute' => 'accountName',
                        'value' => 'SecretHiddenCorp',
                    ],
                ],
            ]))
            ->build();
        $this->assertSame([], $this->fetchIds(Contact::ENTITY_TYPE, $qOrderAndWhere));

        // 7. Nested NOT subquery must NOT exclude cSecret as a blind oracle.
        $qNotSub = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::NOT,
                'value' => [
                    [
                        'type' => Type::EQUALS,
                        'attribute' => 'account.name',
                        'value' => 'SecretHiddenCorp',
                    ],
                ],
            ]))
            ->build();
        $notSubIds = $this->fetchIds(Contact::ENTITY_TYPE, $qNotSub);
        $this->assertContains($cSecret->getId(), $notSubIds);
        $this->assertContains($cNone->getId(), $notSubIds);
    }

    public function testHasManyManyManyAndIsLinkedEnforceForeignRecordAcl(): void
    {
        $otherUser = $this->createUser('bug45_other_2', []);
        $tester = $this->authenticateRegularUser('bug45_tester_2', [
            'Account' => ['read' => 'all'],
            'Opportunity' => ['read' => 'own'],
            'Contact' => ['read' => 'own'],
        ]);

        $em = $this->getEntityManager();

        $accOwn = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'AccWithOwnChildren']);
        $accSecret = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'AccWithSecretChildren']);
        $accEmpty = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'AccEmpty']);

        $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'OwnOpp',
            'accountId' => $accOwn->getId(),
            'stage' => Opportunity::STAGE_CLOSED_WON,
            'assignedUserId' => $tester->getId(),
        ]);
        $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'SecretOpp',
            'accountId' => $accSecret->getId(),
            'stage' => Opportunity::STAGE_CLOSED_WON,
            'assignedUserId' => $otherUser->getId(),
        ]);

        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'SharedLastName',
            'assignedUserId' => $tester->getId(),
        ]);
        $secretContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'SharedLastName',
            'assignedUserId' => $otherUser->getId(),
        ]);

        $em->getRDBRepository(Account::ENTITY_TYPE)->getRelation($accOwn, 'contacts')->relate($ownContact);
        $em->getRDBRepository(Account::ENTITY_TYPE)->getRelation($accSecret, 'contacts')->relate($secretContact);

        $factory = $this->createSelectBuilderFactory();

        // 1. HAS_MANY dotted equals -> only accOwn matches, NOT accSecret.
        $qHasMany = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => 'opportunities.stage',
                'value' => Opportunity::STAGE_CLOSED_WON,
            ]))
            ->build();
        $this->assertSame([$accOwn->getId()], $this->fetchIds(Account::ENTITY_TYPE, $qHasMany));

        // 2. HAS_MANY isLinked / isNotLinked -> accSecret behaves identically to accEmpty.
        $qOppLinked = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::IS_LINKED_WITH_ANY,
                'attribute' => 'opportunities',
            ]))
            ->build();
        $this->assertSame([$accOwn->getId()], $this->fetchIds(Account::ENTITY_TYPE, $qOppLinked));

        $qOppNotLinked = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::IS_LINKED_WITH_NONE,
                'attribute' => 'opportunities',
            ]))
            ->build();
        $oppNotLinkedIds = $this->fetchIds(Account::ENTITY_TYPE, $qOppNotLinked);
        $this->assertContains($accSecret->getId(), $oppNotLinkedIds);
        $this->assertContains($accEmpty->getId(), $oppNotLinkedIds);
        $this->assertNotContains($accOwn->getId(), $oppNotLinkedIds);

        // 3. MANY_MANY dotted equals -> only accOwn matches, NOT accSecret.
        $qManyMany = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => 'contacts.lastName',
                'value' => 'SharedLastName',
            ]))
            ->build();
        $this->assertSame([$accOwn->getId()], $this->fetchIds(Account::ENTITY_TYPE, $qManyMany));

        // 4. MANY_MANY isLinked / isNotLinked -> accSecret behaves identically to accEmpty.
        $qContactsLinked = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::IS_LINKED_WITH_ANY,
                'attribute' => 'contacts',
            ]))
            ->build();
        $this->assertSame([$accOwn->getId()], $this->fetchIds(Account::ENTITY_TYPE, $qContactsLinked));

        $qContactsNotLinked = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::IS_LINKED_WITH_NONE,
                'attribute' => 'contacts',
            ]))
            ->build();
        $contactsNotLinkedIds = $this->fetchIds(Account::ENTITY_TYPE, $qContactsNotLinked);
        $this->assertContains($accSecret->getId(), $contactsNotLinkedIds);
        $this->assertContains($accEmpty->getId(), $contactsNotLinkedIds);
        $this->assertNotContains($accOwn->getId(), $contactsNotLinkedIds);
    }

    public function testInCategoryEnforcesAclOnDescendantCategories(): void
    {
        $otherUser = $this->createUser('bug45_other_3', []);
        $tester = $this->authenticateRegularUser('bug45_tester_3', [
            'Document' => ['read' => 'all'],
            'DocumentFolder' => ['read' => 'own'],
        ]);

        $em = $this->getEntityManager();

        $rootFolder = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'RootFolder',
        ], [SaveOption::CREATED_BY_ID => $tester->getId()]);
        $ownSubFolder = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'OwnSubFolder',
            'parentId' => $rootFolder->getId(),
        ], [SaveOption::CREATED_BY_ID => $tester->getId()]);
        $secretSubFolder = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'SecretSubFolder',
            'parentId' => $rootFolder->getId(),
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId()]);

        $acl = $this->getContainer()->getByClass(\Espo\Core\Acl::class);
        $this->assertTrue($acl->checkEntityRead($rootFolder));
        $this->assertTrue($acl->checkEntityRead($ownSubFolder));
        $this->assertFalse($acl->checkEntityRead($secretSubFolder));

        $docOwn = $em->createEntity(Document::ENTITY_TYPE, [
            'name' => 'DocInOwnSub',
            'folderId' => $ownSubFolder->getId(),
        ]);
        $em->createEntity(Document::ENTITY_TYPE, [
            'name' => 'DocInSecretSub',
            'folderId' => $secretSubFolder->getId(),
        ]);

        $factory = $this->createSelectBuilderFactory();

        $query = $factory->create()
            ->from(Document::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => 'inCategory',
                'attribute' => 'folder',
                'value' => $rootFolder->getId(),
            ]))
            ->build();

        $this->assertSame([$docOwn->getId()], $this->fetchIds(Document::ENTITY_TYPE, $query));
    }

    public function testPortalUserEnforcesPortalAccountAclOnForeignJoin(): void
    {
        $em = $this->getEntityManager();

        $portalAccount = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'PortalOwnAccount']);
        $otherAccount = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'OtherTenantSecretAccount']);
        $portalContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'PortalOwnContact',
            'accountId' => $portalAccount->getId(),
        ]);
        $otherContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'OtherTenantContact',
            'accountId' => $otherAccount->getId(),
        ]);

        $portal = $em->createEntity('Portal', ['name' => 'Bug45Portal']);

        $this->createUser(
            [
                'userName' => 'bug45_portal_user',
                'portalsIds' => [$portal->getId()],
                'contactId' => $portalContact->getId(),
                'accountsIds' => [$portalAccount->getId()],
            ],
            [
                'data' => [
                    'Contact' => ['read' => 'all'],
                    'Account' => ['read' => 'account'],
                ],
            ],
            true
        );

        $this->auth(userName: 'bug45_portal_user', portalId: $portal->getId());
        $app = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($app);

        $portalUser = $this->getContainer()->getByClass(User::class);
        $factory = $this->createSelectBuilderFactory();

        $qSecret = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($portalUser)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => 'accountName',
                'value' => 'OtherTenantSecretAccount',
            ]))
            ->build();
        $this->assertSame([], $this->fetchIds(Contact::ENTITY_TYPE, $qSecret));

        $qOwn = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($portalUser)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => 'accountName',
                'value' => 'PortalOwnAccount',
            ]))
            ->build();
        $ownIds = $this->fetchIds(Contact::ENTITY_TYPE, $qOwn);
        $this->assertContains($portalContact->getId(), $ownIds);
        $this->assertNotContains($otherContact->getId(), $ownIds);
    }

    public function testReadAllAndEmailAddressBackwardCompatibility(): void
    {
        $otherUser = $this->createUser('bug45_other_4', []);
        $tester = $this->authenticateRegularUser('bug45_tester_4', [
            'Contact' => ['read' => 'all'],
            'Account' => ['read' => 'all'],
        ]);

        $em = $this->getEntityManager();

        $otherAccount = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'AllReadableAccount',
            'assignedUserId' => $otherUser->getId(),
        ]);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'BcContact',
            'accountId' => $otherAccount->getId(),
            'emailAddress' => 'bug45bc@example.com',
        ]);

        $factory = $this->createSelectBuilderFactory();

        $qAccount = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => 'accountName',
                'value' => 'AllReadableAccount',
            ]))
            ->build();
        $this->assertSame([$contact->getId()], $this->fetchIds(Contact::ENTITY_TYPE, $qAccount));

        $qEmail = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => 'emailAddress',
                'value' => 'bug45bc@example.com',
            ]))
            ->build();
        $this->assertSame([$contact->getId()], $this->fetchIds(Contact::ENTITY_TYPE, $qEmail));
    }

    public function testMandatoryAclFalseNoteEnforcedOnTeamNotesAndPortalBooleanPipelineAllowed(): void
    {
        $otherUser = $this->createUser('bug45_other_5', []);
        $tester = $this->authenticateRegularUser('bug45_tester_5', [
            'Team' => ['read' => 'all'],
        ]);

        $em = $this->getEntityManager();
        $team = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'SecretNotesTeam']);
        $secretNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'TopSecretTeamPlan999',
            'isInternal' => true,
            'targetType' => Note::TARGET_TEAMS,
            'teamsIds' => [$team->getId()],
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId()]);
        $this->assertNotEmpty($secretNote->getId());

        $factory = $this->createSelectBuilderFactory();

        // R1 #3 [HIGH]: Note has scopes.Note.acl=false + app/acl.json mandatory read=own.
        // Filtering Team by notes.post or isLinked(notes) MUST NOT leak otherUser's Note!
        $qTeamNotePost = $factory->create()
            ->from(Team::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::CONTAINS,
                'attribute' => 'notes.post',
                'value' => 'TopSecretTeamPlan999',
            ]))
            ->build();
        $this->assertSame([], $this->fetchIds(Team::ENTITY_TYPE, $qTeamNotePost));

        $qTeamNoteIsLinked = $factory->create()
            ->from(Team::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::IS_LINKED_WITH_ANY,
                'attribute' => 'notes',
            ]))
            ->build();
        $this->assertNotContains($team->getId(), $this->fetchIds(Team::ENTITY_TYPE, $qTeamNoteIsLinked));
    }

    public function testWave227cInCategoryMultipleOrOuterProjectionIsolationAndSystemUserProbing(): void
    {
        $otherUser = $this->createUser('bug45_227c_other_1', []);
        $tester = $this->authenticateRegularUser('bug45_227c_tester_1', [
            'Document' => ['read' => 'all'],
            'DocumentFolder' => ['read' => 'own'],
            'Contact' => ['read' => 'all'],
            'Account' => ['read' => 'own'],
            'User' => ['read' => 'own'],
        ]);

        $em = $this->getEntityManager();
        $factory = $this->createSelectBuilderFactory();

        // 1. Finding #1 / W227-05: 2x BELONGS_TO inCategory combined with OR must NOT crash (1066 duplicate alias)
        //    and must NOT silently drop rows where folderId IS NULL!
        $rootA = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'RootA'], [SaveOption::CREATED_BY_ID => $tester->getId()]);
        $rootB = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'RootB'], [SaveOption::CREATED_BY_ID => $tester->getId()]);
        $ownChild = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'OwnChild', 'parentId' => $rootA->getId()], [SaveOption::CREATED_BY_ID => $tester->getId()]);
        $secretChild = $em->createEntity(DocumentFolder::ENTITY_TYPE, ['name' => 'SecretChild', 'parentId' => $rootA->getId()], [SaveOption::CREATED_BY_ID => $otherUser->getId()]);

        $docOwn = $em->createEntity(Document::ENTITY_TYPE, ['name' => 'Doc227cOwn', 'folderId' => $ownChild->getId()]);
        $docSecret = $em->createEntity(Document::ENTITY_TYPE, ['name' => 'Doc227cSecret', 'folderId' => $secretChild->getId()]);
        $docNullFolder = $em->createEntity(Document::ENTITY_TYPE, ['name' => 'Doc227cPublicNullFolder']);

        $qOrInCat = $factory->create()
            ->from(Document::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::OR,
                'value' => [
                    ['type' => 'inCategory', 'attribute' => 'folder', 'value' => $rootA->getId()],
                    ['type' => 'inCategory', 'attribute' => 'folder', 'value' => $rootB->getId()],
                    ['type' => Type::EQUALS, 'attribute' => 'name', 'value' => 'Doc227cPublicNullFolder'],
                ],
            ]))
            ->build();

        $inCatIds = $this->fetchIds(Document::ENTITY_TYPE, $qOrInCat);
        $this->assertContains($docOwn->getId(), $inCatIds);
        $this->assertContains($docNullFolder->getId(), $inCatIds);
        $this->assertNotContains($docSecret->getId(), $inCatIds);

        // 2. W227-03: OR [firstName='Alice227c', account.name='SecretCorp227c'] combined with SELECT accountName +
        //    ORDER BY accountName must preserve outer projection & order without outer join collision!
        $ownAcc = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'OwnCorp227c', 'assignedUserId' => $tester->getId()]);
        $secretAcc = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'SecretCorp227c', 'assignedUserId' => $otherUser->getId()]);
        $alice = $em->createEntity(Contact::ENTITY_TYPE, ['firstName' => 'Alice227c', 'lastName' => 'Visible', 'accountId' => $ownAcc->getId()]);
        $bobSecret = $em->createEntity(Contact::ENTITY_TYPE, ['firstName' => 'Bob227c', 'lastName' => 'Hidden', 'accountId' => $secretAcc->getId()]);

        $qProj = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withSearchParams(SearchParams::fromRaw([
                'select' => ['id', 'firstName', 'accountName'],
                'orderBy' => 'accountName',
                'order' => SearchParams::ORDER_ASC,
                'where' => [
                    [
                        'type' => Type::OR,
                        'value' => [
                            ['type' => Type::EQUALS, 'attribute' => 'firstName', 'value' => 'Alice227c'],
                            ['type' => Type::EQUALS, 'attribute' => 'account.name', 'value' => 'SecretCorp227c'],
                        ],
                    ],
                ],
            ]))
            ->build();

        $rows = [...$em->getRDBRepository(Contact::ENTITY_TYPE)->clone($qProj)->find()];
        $this->assertCount(1, $rows);
        $this->assertSame($alice->getId(), $rows[0]->getId());
        $this->assertSame('OwnCorp227c', $rows[0]->get('accountName'));
        $this->assertNotSame($bobSecret->getId(), $rows[0]->getId());

        // 3. W227-04: User read=own MUST NOT probe `system` user via createdBy.userName!
        $systemUserId = (string) ($this->getConfig()->get('systemUserId') ?: 'system');
        $sysContact = $em->createEntity(
            Contact::ENTITY_TYPE,
            ['firstName' => 'SysCreated227c', 'lastName' => 'Actor'],
            [SaveOption::CREATED_BY_ID => $systemUserId]
        );
        $this->assertNotEmpty($sysContact->getId());

        $qSysProbe = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => 'createdBy.userName',
                'value' => 'system',
            ]))
            ->build();
        $this->assertSame([], $this->fetchIds(Contact::ENTITY_TYPE, $qSysProbe));
    }

    public function testWave227cBuiltInCustomWhereAttributesAndAttachmentForbiddenFieldAcl(): void
    {
        $em = $this->getEntityManager();
        $otherUser = $this->createUser('bug45_227c_other_2', []);
        $ownTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'OwnTeam227c']);
        $secretTeam = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'SecretTeam227c']);

        $this->createUser(
            [
                'userName' => 'bug45_227c_tester_2',
                'teamsIds' => [$ownTeam->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    'Contact' => ['read' => 'all'],
                    'Account' => ['read' => 'own'],
                    'Opportunity' => ['read' => 'all'],
                    'Meeting' => ['read' => 'all'],
                    'Call' => ['read' => 'all'],
                    'Lead' => false,
                    'Team' => ['read' => 'team'],
                    'User' => ['read' => 'all'],
                    'Email' => ['read' => 'all'],
                ],
                Role::FIELD_FIELD_DATA => [
                    'Email' => [
                        'body' => ['read' => 'no'],
                    ],
                ],
                'portalPermission' => 'no',
            ]
        );
        $this->authenticate('bug45_227c_tester_2');
        $tester = $this->getContainer()->getByClass(User::class);
        $factory = $this->createSelectBuilderFactory();

        // 1. Contact.accountAnyId, Contact.title, Contact.accountIsInactive
        $ownAcc = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'OwnAcc227cB', 'assignedUserId' => $tester->getId()]);
        $secretAcc = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'SecretAcc227cB', 'assignedUserId' => $otherUser->getId()]);

        $cOwn = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'C227cOwn', 'accountId' => $ownAcc->getId()]);
        $cSecret = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'C227cSecret', 'accountId' => $secretAcc->getId()]);
        $cUnlinked = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'C227cUnlinked']);

        $em->getRDBRepository(Contact::ENTITY_TYPE)->getRelation($cOwn, 'accounts')->updateColumns($ownAcc, ['role' => 'OwnChief227c', 'isInactive' => true]);
        $em->getRDBRepository(Contact::ENTITY_TYPE)->getRelation($cSecret, 'accounts')->updateColumns($secretAcc, ['role' => 'SecretChief227c', 'isInactive' => true]);

        // accountAnyId on secret Account -> Forbidden!
        $anyIdForbidden = false;
        try {
            $factory->create()
                ->from(Contact::ENTITY_TYPE)
                ->forUser($tester)
                ->withStrictAccessControl()
                ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'accountAnyId', 'value' => $secretAcc->getId()]))
                ->build();
        } catch (Forbidden) {
            $anyIdForbidden = true;
        }
        $this->assertTrue($anyIdForbidden, 'Contact.accountAnyId with unreadable Account ID must throw Forbidden.');

        // accountAnyId on own Account -> returns cOwn.
        $qAnyOwn = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'accountAnyId', 'value' => $ownAcc->getId()]))
            ->build();
        $this->assertSame([$cOwn->getId()], $this->fetchIds(Contact::ENTITY_TYPE, $qAnyOwn));

        // accountAnyId isNull -> treats cSecret identically to cUnlinked (excludes cOwn).
        $qAnyNull = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::IS_NULL, 'attribute' => 'accountAnyId']))
            ->build();
        $anyNullIds = $this->fetchIds(Contact::ENTITY_TYPE, $qAnyNull);
        $this->assertContains($cSecret->getId(), $anyNullIds);
        $this->assertContains($cUnlinked->getId(), $anyNullIds);
        $this->assertNotContains($cOwn->getId(), $anyNullIds);

        // title -> blocks SecretChief227c, matches OwnChief227c.
        $qTitleSecret = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'title', 'value' => 'SecretChief227c']))
            ->build();
        $this->assertSame([], $this->fetchIds(Contact::ENTITY_TYPE, $qTitleSecret));

        $qTitleOwn = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'title', 'value' => 'OwnChief227c']))
            ->build();
        $this->assertSame([$cOwn->getId()], $this->fetchIds(Contact::ENTITY_TYPE, $qTitleOwn));

        // accountIsInactive=true -> returns cOwn, NOT cSecret!
        $qInactive = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::IS_TRUE, 'attribute' => 'accountIsInactive']))
            ->build();
        $inactiveIds = $this->fetchIds(Contact::ENTITY_TYPE, $qInactive);
        $this->assertContains($cOwn->getId(), $inactiveIds);
        $this->assertNotContains($cSecret->getId(), $inactiveIds);

        // 2. Contact.hasPortalUser with portalPermission=no -> returns 0 rows even when Contact has a Portal user!
        $portal = $em->createEntity('Portal', ['name' => 'Portal227cCheck']);
        $this->createUser(
            ['userName' => 'portal_227c_hidden', 'portalsIds' => [$portal->getId()], 'contactId' => $cOwn->getId()],
            [],
            true
        );
        $qHasPortal = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::IS_TRUE, 'attribute' => 'hasPortalUser']))
            ->build();
        $this->assertSame([], $this->fetchIds(Contact::ENTITY_TYPE, $qHasPortal));

        // 3. User.position notEquals (Finding #4 typo fix + Team ACL)
        $em->getRDBRepository(User::ENTITY_TYPE)->getRelation($otherUser, 'teams')->relate($secretTeam, ['role' => 'SecretBoss227c']);
        $qPosSecret = $factory->create()
            ->from(User::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'position', 'value' => 'SecretBoss227c']))
            ->build();
        $this->assertSame([], $this->fetchIds(User::ENTITY_TYPE, $qPosSecret));

        $qPosNotEq = $factory->create()
            ->from(User::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::NOT_EQUALS, 'attribute' => 'position', 'value' => 'NonExistentRole227c']))
            ->build();
        $this->assertContains($tester->getId(), $this->fetchIds(User::ENTITY_TYPE, $qPosNotEq));

        // 4. Meeting.acceptanceStatus & Call.acceptanceStatus with Lead=no: succeeds without Forbidden,
        //    omits LeadMeeting/CallLead (no secret Lead oracle), still matches readable Contact!
        $secretLead = $em->createEntity(Lead::ENTITY_TYPE, ['lastName' => 'HiddenLead227c']);
        $mLeadOnly = $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'LeadAcceptedMeeting227c',
            'dateStart' => '2026-12-22 10:00:00',
            'dateEnd' => '2026-12-22 11:00:00',
            'assignedUserId' => $otherUser->getId(),
        ]);
        $em->getRDBRepository(Meeting::ENTITY_TYPE)->getRelation($mLeadOnly, 'users')->unrelate($otherUser);
        $em->getRDBRepository(Meeting::ENTITY_TYPE)->getRelation($mLeadOnly, 'leads')->relate($secretLead, ['status' => Meeting::ATTENDEE_STATUS_ACCEPTED]);

        $mContactOwn = $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'ContactAcceptedMeeting227c',
            'dateStart' => '2026-12-22 12:00:00',
            'dateEnd' => '2026-12-22 13:00:00',
            'assignedUserId' => $otherUser->getId(),
        ]);
        $em->getRDBRepository(Meeting::ENTITY_TYPE)->getRelation($mContactOwn, 'users')->unrelate($otherUser);
        $em->getRDBRepository(Meeting::ENTITY_TYPE)->getRelation($mContactOwn, 'contacts')->relate($cOwn, ['status' => Meeting::ATTENDEE_STATUS_ACCEPTED]);

        $qMeetAcc = $factory->create()
            ->from(Meeting::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'acceptanceStatus', 'value' => Meeting::ATTENDEE_STATUS_ACCEPTED]))
            ->build();
        $meetAccIds = $this->fetchIds(Meeting::ENTITY_TYPE, $qMeetAcc);
        $this->assertContains($mContactOwn->getId(), $meetAccIds);
        $this->assertNotContains($mLeadOnly->getId(), $meetAccIds);

        $cLeadOnly = $em->createEntity(Call::ENTITY_TYPE, [
            'name' => 'LeadAcceptedCall227c',
            'dateStart' => '2026-12-22 14:00:00',
            'dateEnd' => '2026-12-22 14:30:00',
            'assignedUserId' => $otherUser->getId(),
        ]);
        $em->getRDBRepository(Call::ENTITY_TYPE)->getRelation($cLeadOnly, 'users')->unrelate($otherUser);
        $em->getRDBRepository(Call::ENTITY_TYPE)->getRelation($cLeadOnly, 'leads')->relate($secretLead, ['status' => Meeting::ATTENDEE_STATUS_ACCEPTED]);

        $qCallAcc = $factory->create()
            ->from(Call::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'acceptanceStatus', 'value' => Meeting::ATTENDEE_STATUS_ACCEPTED]))
            ->build();
        $this->assertNotContains($cLeadOnly->getId(), $this->fetchIds(Call::ENTITY_TYPE, $qCallAcc));

        // 5. Finding #5 / W227-02: Email.attachments (HAS_CHILDREN) with Email.body read=no MUST NOT leak
        //    `role = 'Inline Attachment'` filenames while preserving regular `role = 'Attachment'`!
        $email = $em->createEntity(Email::ENTITY_TYPE, ['name' => 'EmailWithInlineAndFile227c', 'status' => Email::STATUS_ARCHIVED]);
        $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'inline-body-secret-227c.png',
            'type' => 'image/png',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $email->getId(),
        ]);
        $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'regular-attachment-227c.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $email->getId(),
        ]);

        $qInlineLeak = $factory->create()
            ->from(Email::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'attachments.name', 'value' => 'inline-body-secret-227c.png']))
            ->build();
        $this->assertSame([], $this->fetchIds(Email::ENTITY_TYPE, $qInlineLeak));

        $qRegularOk = $factory->create()
            ->from(Email::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'attachments.name', 'value' => 'regular-attachment-227c.pdf']))
            ->build();
        $this->assertSame([$email->getId()], $this->fetchIds(Email::ENTITY_TYPE, $qRegularOk));

        // 6. R1 #1: `on` / `expression` operators must NOT bypass custom-where ACL on real MariaDB!
        $onSecretForbidden = false;
        try {
            $factory->create()
                ->from(Contact::ENTITY_TYPE)
                ->forUser($tester)
                ->withStrictAccessControl()
                ->withWhere(WhereItem::fromRaw(['type' => Type::ON, 'attribute' => 'accountAnyId', 'value' => $secretAcc->getId()]))
                ->build();
        } catch (Forbidden) {
            $onSecretForbidden = true;
        }
        $this->assertTrue($onSecretForbidden, 'R1 #1: Contact.accountAnyId with Type::ON on unreadable Account must throw Forbidden.');

        $qOnPortal = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::ON, 'attribute' => 'hasPortalUser', 'value' => true]))
            ->build();
        $this->assertSame([], $this->fetchIds(Contact::ENTITY_TYPE, $qOnPortal), 'R1 #1: Type::ON on hasPortalUser must enforce User ACL.');

        $qOnMeet = $factory->create()
            ->from(Meeting::ENTITY_TYPE)
            ->forUser($tester)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::ON, 'attribute' => 'acceptanceStatus', 'value' => Meeting::ATTENDEE_STATUS_ACCEPTED]))
            ->build();
        $this->assertNotContains($mLeadOnly->getId(), $this->fetchIds(Meeting::ENTITY_TYPE, $qOnMeet), 'R1 #1: Type::ON on acceptanceStatus must omit forbidden LeadMeeting.');

        // R3 #1: Type::EXPRESSION with trailing colon + space (`title: `, `title!=: `) under withAccessControlFilter()->withWherePermissionCheck()
        foreach (['title: ', 'title!=: '] as $exprBypass) {
            $exprBlocked = false;
            try {
                $factory->create()
                    ->from(Contact::ENTITY_TYPE)
                    ->forUser($tester)
                    ->withAccessControlFilter()
                    ->withWherePermissionCheck()
                    ->withWhere(WhereItem::fromRaw(['type' => Type::EXPRESSION, 'attribute' => $exprBypass]))
                    ->build();
            } catch (BadRequest|Forbidden) {
                $exprBlocked = true;
            }
            $this->assertTrue($exprBlocked, "R3 #1: Type::EXPRESSION '{$exprBypass}' must be blocked under withWherePermissionCheck().");
        }

        // 7. R1 #2 & #3: User with NO forbidden fields on Email (Email read=all, Account read=no) MUST STILL
        //    enforce cross-entity, same-entity cross-record, and half-bound `related` guards on `Email.attachments`
        //    (despite LinkConverters\Attachments defining relationConditions['OR'])!
        $noForbiddenEmailUser = $this->authenticateRegularUser('bug45_227c_att_noforbidden', [
            'Email' => ['read' => 'all'],
            'Account' => false,
        ]);

        $emailA = $em->createEntity(Email::ENTITY_TYPE, ['name' => 'EmailA227cR1', 'status' => Email::STATUS_ARCHIVED]);
        $emailB = $em->createEntity(Email::ENTITY_TYPE, ['name' => 'EmailB227cR1', 'status' => Email::STATUS_ARCHIVED]);

        // Cross-entity relatedType=Account (forbidden!)
        $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'cross-entity-related-227c.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $emailA->getId(),
            'relatedType' => Account::ENTITY_TYPE,
            'relatedId' => $secretAcc->getId(),
        ]);
        // Same-entity cross-record relatedId=$emailB->id != parentId=$emailA->id
        $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'same-entity-other-record-227c.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $emailA->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $emailB->getId(),
        ]);
        // Half-bound relatedType=Account, relatedId=null
        $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'half-bound-related-227c.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $emailA->getId(),
            'relatedType' => Account::ENTITY_TYPE,
            'relatedId' => null,
        ]);
        // Positive control: self-related (relatedType=Email, relatedId=$emailA->id)
        $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'self-related-ok-227c.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $emailA->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $emailA->getId(),
        ]);

        foreach (['cross-entity-related-227c.pdf', 'same-entity-other-record-227c.pdf', 'half-bound-related-227c.pdf'] as $blockedName) {
            $qBlocked = $factory->create()
                ->from(Email::ENTITY_TYPE)
                ->forUser($noForbiddenEmailUser)
                ->withAccessControlFilter()
                ->withWherePermissionCheck()
                ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'attachments.name', 'value' => $blockedName]))
                ->build();
            $this->assertSame([], $this->fetchIds(Email::ENTITY_TYPE, $qBlocked), "R1 #2/#3: Email.attachments must block '$blockedName'.");
        }

        $qSelfOk = $factory->create()
            ->from(Email::ENTITY_TYPE)
            ->forUser($noForbiddenEmailUser)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'attachments.name', 'value' => 'self-related-ok-227c.pdf']))
            ->build();
        $this->assertSame([$emailA->getId()], $this->fetchIds(Email::ENTITY_TYPE, $qSelfOk));

        // 8. R2 #2: Note.attachments must block cross-entity relatedType=Account when Note.parentType != Account,
        //    while preserving legitimate stream-parent Note attachment (relatedType == Note.parentType && relatedId == Note.parentId)!
        $noteParent = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Note227cR2',
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $emailA->getId(),
        ], [SaveOption::CREATED_BY_ID => $noForbiddenEmailUser->getId()]);

        $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'note-cross-entity-secret-227c.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $noteParent->getId(),
            'relatedType' => Account::ENTITY_TYPE,
            'relatedId' => $secretAcc->getId(),
        ]);
        $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'note-stream-parent-ok-227c.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $noteParent->getId(),
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => $emailA->getId(),
        ]);

        $qNoteCrossBlocked = $factory->create()
            ->from(Note::ENTITY_TYPE)
            ->forUser($noForbiddenEmailUser)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'attachments.name', 'value' => 'note-cross-entity-secret-227c.pdf']))
            ->build();
        $this->assertSame([], $this->fetchIds(Note::ENTITY_TYPE, $qNoteCrossBlocked));

        $qNoteStreamParentOk = $factory->create()
            ->from(Note::ENTITY_TYPE)
            ->forUser($noForbiddenEmailUser)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'attachments.name', 'value' => 'note-stream-parent-ok-227c.pdf']))
            ->build();
        $this->assertSame([$noteParent->getId()], $this->fetchIds(Note::ENTITY_TYPE, $qNoteStreamParentOk));
    }

    public function testWave227dFailClosedAndNestingComplexExprWrapAndDocumentFileCrossRecordAcl(): void
    {
        $em = $this->getEntityManager();
        $otherUser = $this->createUser('bug45_227d_other', []);

        // User with 0 teams and Account read=team (OnlyTeam emits fail-closed false), Contact read=all, Document read=all!
        $noTeamUser = $this->authenticateRegularUser('bug45_227d_noteam', [
            'Contact' => ['read' => 'all'],
            'Account' => ['read' => 'team'],
            'Document' => ['read' => 'all'],
            'Email' => false,
        ]);

        $secretAcc = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'SecretAcc227d', 'assignedUserId' => $otherUser->getId()]);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, ['lastName' => 'Contact227d', 'accountId' => $secretAcc->getId()]);
        $em->getRDBRepository(Contact::ENTITY_TYPE)->getRelation($contact, 'accounts')->updateColumns($secretAcc, ['role' => 'SecretCEO227d']);

        $factory = $this->createSelectBuilderFactory();

        // 1. Finding #1 [CRITICAL]: Nested AND([title='SecretCEO227d']) for 0-team Account read=team user
        //    MUST return 0 rows (never fail open returning all contacts!), and NOT([title='SecretCEO227d']) must return contact!
        $qNestedAnd = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($noTeamUser)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::AND,
                'value' => [
                    ['type' => Type::EQUALS, 'attribute' => 'title', 'value' => 'SecretCEO227d'],
                ],
            ]))
            ->build();
        $this->assertSame([], $this->fetchIds(Contact::ENTITY_TYPE, $qNestedAnd), 'Wave #227d #1: Nested AND fail-closed must return 0 rows.');

        $qNestedNot = $factory->create()
            ->from(Contact::ENTITY_TYPE)
            ->forUser($noTeamUser)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::NOT,
                'value' => [
                    ['type' => Type::EQUALS, 'attribute' => 'title', 'value' => 'SecretCEO227d'],
                ],
            ]))
            ->build();
        $this->assertContains($contact->getId(), $this->fetchIds(Contact::ENTITY_TYPE, $qNestedNot), 'Wave #227d #1: NOT([fail-closed]) must not silently drop all rows.');

        // 2. Finding #2 [HIGH]: LOWER:(title) complex expression under withAccessControlFilter()->withWherePermissionCheck() MUST throw BadRequest!
        $complexBlocked = false;
        try {
            $factory->create()
                ->from(Contact::ENTITY_TYPE)
                ->forUser($noTeamUser)
                ->withAccessControlFilter()
                ->withWherePermissionCheck()
                ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'LOWER:(title)', 'value' => 'secretceo227d']))
                ->build();
        } catch (BadRequest) {
            $complexBlocked = true;
        }
        $this->assertTrue($complexBlocked, 'Wave #227d #2: LOWER:(title) must throw BadRequest.');

        // 3. Finding #3 [HIGH]: Document.fileName MUST block cross-record Attachment (bound to forbidden Email)
        //    while preserving legitimate own Document.file Attachment!
        $secretEmail = $em->createEntity(Email::ENTITY_TYPE, ['name' => 'SecretEmail227d', 'status' => Email::STATUS_ARCHIVED]);
        $forbiddenEmailAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'forbidden-email-file-227d.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => $secretEmail->getId(),
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId()]);

        $docCross = $em->createEntity(Document::ENTITY_TYPE, ['name' => 'DocCross227d']);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()->update()->in(Document::ENTITY_TYPE)->set(['fileId' => $forbiddenEmailAtt->getId()])->where(['id' => $docCross->getId()])->build()
        );

        $docOwn = $em->createEntity(Document::ENTITY_TYPE, ['name' => 'DocOwn227d']);
        $ownDocAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'legit-doc-file-227d.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'file',
            'relatedType' => Document::ENTITY_TYPE,
            'relatedId' => $docOwn->getId(),
        ], [SaveOption::CREATED_BY_ID => $otherUser->getId()]);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()->update()->in(Document::ENTITY_TYPE)->set(['fileId' => $ownDocAtt->getId()])->where(['id' => $docOwn->getId()])->build()
        );

        $qCrossFile = $factory->create()
            ->from(Document::ENTITY_TYPE)
            ->forUser($noTeamUser)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'fileName', 'value' => 'forbidden-email-file-227d.pdf']))
            ->build();
        $this->assertSame([], $this->fetchIds(Document::ENTITY_TYPE, $qCrossFile), 'Wave #227d #3: Document.fileName must NOT leak Attachment bound to forbidden Email.');

        $qOwnFile = $factory->create()
            ->from(Document::ENTITY_TYPE)
            ->forUser($noTeamUser)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'fileName', 'value' => 'legit-doc-file-227d.pdf']))
            ->build();
        $this->assertSame([$docOwn->getId()], $this->fetchIds(Document::ENTITY_TYPE, $qOwnFile), 'Wave #227d #3 BC: Legitimate Document.fileName must still match.');
    }

    public function testWave228bOneToManyForeignArrayNoneOfAndSuperAdminDeletedCreatorDocumentFile(): void
    {
        $em = $this->getEntityManager();
        $factory = $this->createSelectBuilderFactory();

        // 1. Audit #4: Real MariaDB 1:N foreign ARRAY_NONE_OF / ARRAY_IS_EMPTY on Account.teams.positionList
        //    plus BELONGS_TO User.defaultTeam.positionList subquery isolation & ACL enforcement!
        $teamVip = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'TeamVip228b', 'positionList' => ['VIP_228B']]);
        $teamReg = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'TeamReg228b', 'positionList' => ['REG_228B']]);
        $teamSecret = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'TeamSecret228b', 'positionList' => ['SECRET_228B']]);

        $this->createUser(
            [
                'userName' => 'bug45_228b_tester',
                'teamsIds' => [$teamVip->getId(), $teamReg->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    'Account' => ['read' => 'all'],
                    'Team' => ['read' => 'team'],
                    'User' => ['read' => 'all'],
                ],
            ]
        );
        $this->authenticate('bug45_228b_tester');
        $tester = $this->getContainer()->getByClass(User::class);

        $accBoth = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'AccBoth228b',
            'teamsIds' => [$teamVip->getId(), $teamReg->getId()],
        ]);
        $accRegOnly = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'AccRegOnly228b',
            'teamsIds' => [$teamReg->getId()],
        ]);
        $accNoTeams = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'AccNoTeams228b',
        ]);
        $accSecretOnly = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'AccSecretOnly228b',
            'teamsIds' => [$teamSecret->getId()],
        ]);

        // 1a. ARRAY_NONE_OF ['VIP_228B']: MUST EXCLUDE $accBoth (even though $accBoth also has $teamReg!),
        //     and INCLUDE $accRegOnly, $accNoTeams, $accSecretOnly!
        $qNoneVip = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::ARRAY_NONE_OF,
                'attribute' => 'teams.positionList',
                'value' => ['VIP_228B'],
            ]))
            ->build();
        $noneVipIds = $this->fetchIds(Account::ENTITY_TYPE, $qNoneVip);
        $this->assertNotContains($accBoth->getId(), $noneVipIds, 'Audit #4: 1:N foreign ARRAY_NONE_OF must exclude parent when ANY readable related record has the tag.');
        $this->assertContains($accRegOnly->getId(), $noneVipIds);
        $this->assertContains($accNoTeams->getId(), $noneVipIds);
        $this->assertContains($accSecretOnly->getId(), $noneVipIds);

        // 1b. ARRAY_NONE_OF ['SECRET_228B'] & ARRAY_IS_EMPTY: unreadable $teamSecret MUST NOT create a blind oracle
        //     ($accSecretOnly behaves identically to $accNoTeams)!
        $qNoneSecret = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::ARRAY_NONE_OF,
                'attribute' => 'teams.positionList',
                'value' => ['SECRET_228B'],
            ]))
            ->build();
        $this->assertContains($accSecretOnly->getId(), $this->fetchIds(Account::ENTITY_TYPE, $qNoneSecret), 'Audit #4: Unreadable team must not be probed via 1:N ARRAY_NONE_OF.');

        $qIsEmpty = $factory->create()
            ->from(Account::ENTITY_TYPE)
            ->forUser($tester)
            ->withAccessControlFilter()
            ->withWherePermissionCheck()
            ->withWhere(WhereItem::fromRaw([
                'type' => Type::ARRAY_IS_EMPTY,
                'attribute' => 'teams.positionList',
            ]))
            ->build();
        $isEmptyIds = $this->fetchIds(Account::ENTITY_TYPE, $qIsEmpty);
        $this->assertNotContains($accBoth->getId(), $isEmptyIds);
        $this->assertNotContains($accRegOnly->getId(), $isEmptyIds);
        $this->assertContains($accNoTeams->getId(), $isEmptyIds);
        $this->assertContains($accSecretOnly->getId(), $isEmptyIds, 'Audit #4: Unreadable team must behave as empty in 1:N ARRAY_IS_EMPTY.');

        // 1c. BELONGS_TO foreign arrayAnyOf (User.defaultTeam.positionList): isolated into subquery + blocks secret team
        //     while still matching readable own team! (Use real DI Where\ConverterFactory directly with
        //     applyAccessControl=true since User.defaultTeam is onlyAdmin in entityAcl.)
        $userWithSecretDefault = $this->createUser([
            'userName' => 'bug45_228b_secret_def',
            'teamsIds' => [$teamSecret->getId()],
            'defaultTeamId' => $teamSecret->getId(),
        ], []);
        $userWithOwnDefault = $this->createUser([
            'userName' => 'bug45_228b_own_def',
            'teamsIds' => [$teamVip->getId()],
            'defaultTeamId' => $teamVip->getId(),
        ], []);
        $whereConverter = $this->getInjectableFactory()
            ->create(WhereConverterFactory::class)
            ->create(User::ENTITY_TYPE, $tester);
        $convParams = new WhereConverterParams(useSubQueryIfMany: true, applyAccessControl: true);

        $qbBelongsSecret = OrmSelectBuilder::create()->from(User::ENTITY_TYPE)->select(['id']);
        $qbBelongsSecret->where($whereConverter->convert(
            $qbBelongsSecret,
            WhereItem::fromRaw([
                'type' => Type::ARRAY_ANY_OF,
                'attribute' => 'defaultTeam.positionList',
                'value' => ['SECRET_228B'],
            ]),
            $convParams
        ));
        $qBelongsArraySecret = $qbBelongsSecret->build();
        $this->assertEmpty($qBelongsArraySecret->getRaw()['joins'] ?? [], 'Audit #4: BELONGS_TO foreign arrayAnyOf must isolate ACL join into subquery (no outer joins).');
        $this->assertEmpty($qBelongsArraySecret->getRaw()['leftJoins'] ?? [], 'Audit #4: BELONGS_TO foreign arrayAnyOf must isolate ACL join into subquery (no outer leftJoins).');
        $this->assertNotContains($userWithSecretDefault->getId(), $this->fetchIds(User::ENTITY_TYPE, $qBelongsArraySecret));

        $qbBelongsOwn = OrmSelectBuilder::create()->from(User::ENTITY_TYPE)->select(['id']);
        $qbBelongsOwn->where($whereConverter->convert(
            $qbBelongsOwn,
            WhereItem::fromRaw([
                'type' => Type::ARRAY_ANY_OF,
                'attribute' => 'defaultTeam.positionList',
                'value' => ['VIP_228B'],
            ]),
            $convParams
        ));
        $qBelongsArrayOwn = $qbBelongsOwn->build();
        $this->assertEmpty($qBelongsArrayOwn->getRaw()['joins'] ?? []);
        $this->assertEmpty($qBelongsArrayOwn->getRaw()['leftJoins'] ?? []);
        $this->assertContains($userWithOwnDefault->getId(), $this->fetchIds(User::ENTITY_TYPE, $qBelongsArrayOwn));

        // 2. Audit #3 / W227D-02: SuperAdmin parity on Document.fileName when orphan Attachment creator is soft-deleted!
        $deletedCreator = $this->createUser('bug45_228b_delcreator', []);
        $em->removeEntity($deletedCreator);

        $orphanAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'sa-deleted-creator-228b.pdf',
            'type' => 'application/pdf',
            'role' => Attachment::ROLE_ATTACHMENT,
        ], [SaveOption::CREATED_BY_ID => $deletedCreator->getId()]);

        $docSa = $em->createEntity(Document::ENTITY_TYPE, ['name' => 'DocSaDeletedCreator228b']);
        $em->getQueryExecutor()->execute(
            $em->getQueryBuilder()->update()->in(Document::ENTITY_TYPE)->set(['fileId' => $orphanAtt->getId()])->where(['id' => $docSa->getId()])->build()
        );

        $superAdmin = $this->createUser([
            'type' => User::TYPE_SUPER_ADMIN,
            'userName' => 'bug45_228b_superadmin',
        ], []);
        $superAdmin = $em->getRDBRepositoryByClass(User::class)->getById($superAdmin->getId());
        $this->assertNotNull($superAdmin);
        $qSa = $factory->create()
            ->from(Document::ENTITY_TYPE)
            ->forUser($superAdmin)
            ->withStrictAccessControl()
            ->withWhere(WhereItem::fromRaw(['type' => Type::EQUALS, 'attribute' => 'fileName', 'value' => 'sa-deleted-creator-228b.pdf']))
            ->build();
        $this->assertSame([$docSa->getId()], $this->fetchIds(Document::ENTITY_TYPE, $qSa), 'Audit #3 / W227D-02: SuperAdmin must retain Document.fileName access for orphan attachment with soft-deleted creator.');
    }
}
