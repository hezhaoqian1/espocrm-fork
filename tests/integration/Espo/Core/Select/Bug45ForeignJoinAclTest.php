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

use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Type;
use Espo\Entities\Note;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\DocumentFolder;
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
}
