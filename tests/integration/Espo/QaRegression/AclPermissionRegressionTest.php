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

namespace tests\integration\Espo\QaRegression;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Method;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Type as WhereType;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Task;
use Espo\Tools\Attachment\Api\GetFile;
use integration\Core\NoTransaction;
use tests\integration\Core\BaseTestCase;

class AclPermissionRegressionTest extends BaseTestCase
{
    /**
     * Regression test for commit fc7ac8bd1b: OnlyTeam access control filter honors relation conditions.
     *
     * Both Case and Task share the entity_collaborator middle table distinguished by the
     * relation condition entityType = 'Case' vs entityType = 'Task'. A collaborator row for a
     * Task sharing the same entityId as a private Case in another team must NOT grant OnlyTeam
     * visibility to that Case.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testOnlyTeamAccessControlFilterHonorsRelationConditions(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Team B']);

        $userB = $this->createUser([
            User::FIELD_USER_NAME => 'team-b-reader',
            'lastName' => 'ReaderB',
            'defaultTeamId' => $teamB->getId(),
            'teamsIds' => [$teamB->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                    Table::ACTION_EDIT => Table::LEVEL_TEAM,
                ],
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
            ],
        ]);

        $sharedId = 'qa-shared-mid-id';

        // Insert a Task collaborator row in entity_collaborator with entityType = 'Task'.
        $em->createEntity(Task::ENTITY_TYPE, [
            'id' => $sharedId,
            Field::NAME => 'Task Collaborator Collision',
            'teamsIds' => [$teamA->getId()],
            'collaboratorsIds' => [$userB->getId()],
        ]);

        // Private Case in Team A with the exact same entity ID, NOT collaborated by User B.
        $privateCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'id' => $sharedId,
            Field::NAME => 'Team A Private Case',
            'teamsIds' => [$teamA->getId()],
        ]);

        // Legitimate Case where User B IS a Case collaborator (entityType = 'Case').
        $collaboratorCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Team A Case With User B Collaborator',
            'teamsIds' => [$teamA->getId()],
            'collaboratorsIds' => [$userB->getId()],
        ]);

        // Legitimate in-team Case owned by Team B (positive read + edit control).
        $teamBCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Team B Owned Case',
            'teamsIds' => [$teamB->getId()],
        ]);

        $this->authenticate('team-b-reader');

        $query = $this->getInjectableFactory()
            ->create(SelectBuilderFactory::class)
            ->create()
            ->from(CaseObj::ENTITY_TYPE)
            ->withStrictAccessControl()
            ->build();

        $directIds = [];

        foreach ($this->getEntityManager()->getRDBRepositoryByClass(CaseObj::class)->clone($query)->find() as $case) {
            $directIds[] = $case->getId();
        }

        $this->assertEqualsCanonicalizing(
            [$collaboratorCase->getId(), $teamBCase->getId()],
            $directIds
        );
        $this->assertNotContains($privateCase->getId(), $directIds);

        $serviceResult = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(CaseObj::class)
            ->find(SearchParams::create());

        $serviceIds = [];

        foreach ($serviceResult->getCollection() as $case) {
            $serviceIds[] = $case->getId();
        }

        $this->assertSame(2, $serviceResult->getTotal());
        $this->assertEqualsCanonicalizing(
            [$collaboratorCase->getId(), $teamBCase->getId()],
            $serviceIds
        );
        $this->assertNotContains($privateCase->getId(), $serviceIds);

        // Direct entity-level ACL & service checks: scope-level edit=team is enabled so
        // entity-level denials on privateCase and collaboratorCase are genuinely exercised.
        $acl = $this->getContainer()->getByClass(Acl::class);
        $caseService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(CaseObj::class);

        $this->assertTrue(
            $acl->checkScope(CaseObj::ENTITY_TYPE, Table::ACTION_EDIT),
            'User B must hold Case edit=team at scope level so entity-level edit checks are non-vacuous.'
        );

        $reloadedPrivateCase = $this->getEntityManager()
            ->getRDBRepositoryByClass(CaseObj::class)
            ->getById($privateCase->getId());
        $reloadedCollabCase = $this->getEntityManager()
            ->getRDBRepositoryByClass(CaseObj::class)
            ->getById($collaboratorCase->getId());
        $reloadedTeamBCase = $this->getEntityManager()
            ->getRDBRepositoryByClass(CaseObj::class)
            ->getById($teamBCase->getId());

        $this->assertNotNull($reloadedPrivateCase);
        $this->assertNotNull($reloadedCollabCase);
        $this->assertNotNull($reloadedTeamBCase);

        // Positive control: User B can read and edit Team B's own Case, and update persists in MariaDB.
        $this->assertTrue($acl->checkEntityRead($reloadedTeamBCase));
        $this->assertTrue($acl->checkEntityEdit($reloadedTeamBCase));

        $caseService->update(
            $teamBCase->getId(),
            (object) [Field::NAME => 'Team B Updated Case'],
            UpdateParams::create()
        );

        $persistedTeamBCase = $this->getEntityManager()
            ->getRDBRepositoryByClass(CaseObj::class)
            ->getById($teamBCase->getId());
        $this->assertNotNull($persistedTeamBCase);
        $this->assertSame('Team B Updated Case', $persistedTeamBCase->get(Field::NAME));

        // Negative checks on colliding private Case in Team A (entity-level ACL denial).
        $this->assertFalse($acl->checkEntityRead($reloadedPrivateCase));
        $this->assertFalse($acl->checkEntityEdit($reloadedPrivateCase));

        $privateReadException = null;

        try {
            $caseService->read($privateCase->getId(), ReadParams::create());
        } catch (Forbidden $e) {
            $privateReadException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $privateReadException,
            'Direct read() on colliding private Case must throw Forbidden.'
        );
        $this->assertSame(403, $privateReadException->getCode());

        $privateUpdateException = null;

        try {
            $caseService->update(
                $privateCase->getId(),
                (object) [Field::NAME => 'Tampered Private Case'],
                UpdateParams::create()
            );
        } catch (Forbidden $e) {
            $privateUpdateException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $privateUpdateException,
            'Direct update() on colliding private Case must throw Forbidden.'
        );
        $this->assertSame(403, $privateUpdateException->getCode());

        // Collaborator Case: positive read control + negative edit check (collaborator sharing
        // grants read visibility without escalating to edit permission).
        $this->assertTrue($acl->checkEntityRead($reloadedCollabCase));
        $this->assertFalse($acl->checkEntityEdit($reloadedCollabCase));

        $fetchedCollab = $caseService->read($collaboratorCase->getId(), ReadParams::create())->getEntity();
        $this->assertSame($collaboratorCase->getId(), $fetchedCollab->getId());

        $collabUpdateException = null;

        try {
            $caseService->update(
                $collaboratorCase->getId(),
                (object) [Field::NAME => 'Tampered Collab Case'],
                UpdateParams::create()
            );
        } catch (Forbidden $e) {
            $collabUpdateException = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $collabUpdateException,
            'Direct update() on collaborator-shared Case must throw Forbidden (HTTP 403).'
        );
        $this->assertSame(403, $collabUpdateException->getCode());

        $persistedPrivate = $this->getEntityManager()
            ->getRDBRepositoryByClass(CaseObj::class)
            ->getById($privateCase->getId());
        $this->assertNotNull($persistedPrivate);
        $this->assertSame('Team A Private Case', $persistedPrivate->get(Field::NAME));

        $persistedCollab = $this->getEntityManager()
            ->getRDBRepositoryByClass(CaseObj::class)
            ->getById($collaboratorCase->getId());
        $this->assertNotNull($persistedCollab);
        $this->assertSame('Team A Case With User B Collaborator', $persistedCollab->get(Field::NAME));
    }

    /**
     * Regression test for commit e79a69f5b8: AssignmentChecker::getAddedLinkMultipleIds uses $field . 'Ids'.
     *
     * Previously getAddedLinkMultipleIds() read getFetched('collaboratorsIds') instead of
     * getFetched($field . 'Ids'), causing edits that touch assignedUsersIds on a record already
     * assigned to an out-of-team user to treat that pre-existing user as newly added and throw
     * Forbidden under assignmentPermission = team.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testAssignmentCheckerUsesFieldSpecificFetchedIdsForAssignedUsers(): void
    {
        $metadataSaved = false;
        try {
        $metadata = $this->getMetadata();

        $metadata->set('entityDefs', Task::ENTITY_TYPE, [
            'fields' => [
                Field::ASSIGNED_USERS => [
                    'type' => FieldType::LINK_MULTIPLE,
                    'view' => 'views/fields/assigned-users',
                ],
            ],
            'links' => [
                Field::ASSIGNED_USERS => [
                    'type' => 'hasMany',
                    'entity' => User::ENTITY_TYPE,
                    'relationName' => 'entityUser',
                    'layoutRelationshipsDisabled' => true,
                ],
            ],
        ]);
        $metadataSaved = true;
        $metadata->save();

        $this->getDataManager()->clearCache();
        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication();

        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Team B']);

        $outOfTeamUser1 = $this->createUser([
            User::FIELD_USER_NAME => 'out-team-1',
            'lastName' => 'OutTeam1',
            'defaultTeamId' => $teamA->getId(),
            'teamsIds' => [$teamA->getId()],
        ]);

        $outOfTeamUser2 = $this->createUser([
            User::FIELD_USER_NAME => 'out-team-2',
            'lastName' => 'OutTeam2',
            'defaultTeamId' => $teamA->getId(),
            'teamsIds' => [$teamA->getId()],
        ]);

        $teammate = $this->createUser([
            User::FIELD_USER_NAME => 'team-b-mate',
            'lastName' => 'TeammateB',
            'defaultTeamId' => $teamB->getId(),
            'teamsIds' => [$teamB->getId()],
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'team-b-editor',
            'lastName' => 'EditorB',
            'defaultTeamId' => $teamB->getId(),
            'teamsIds' => [$teamB->getId()],
        ], [
            Role::FIELD_DATA => [
                Task::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'assignmentPermission' => Table::LEVEL_TEAM,
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $task = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Multi-Assigned Task',
            Field::DESCRIPTION => 'Original description',
            'teamsIds' => [$teamB->getId()],
            'assignedUsersIds' => [$outOfTeamUser1->getId()],
        ]);

        $this->authenticate('team-b-editor');

        $taskService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Task::class);

        // Keeping the pre-existing out-of-team assignee while adding an in-team teammate must succeed.
        $updated = $taskService->update(
            $task->getId(),
            (object) [
                'assignedUsersIds' => [$outOfTeamUser1->getId(), $teammate->getId()],
                Field::DESCRIPTION => 'Updated with teammate',
            ],
            UpdateParams::create()
        )->getEntity();

        $this->assertSame('Updated with teammate', $updated->get(Field::DESCRIPTION));
        $this->assertEqualsCanonicalizing(
            [$outOfTeamUser1->getId(), $teammate->getId()],
            $updated->getLinkMultipleIdList(Field::ASSIGNED_USERS)
        );

        // Actually adding a NEW out-of-team user must still be rejected with Forbidden.
        $forbiddenEx = null;

        try {
            $taskService->update(
                $task->getId(),
                (object) [
                    'assignedUsersIds' => [
                        $outOfTeamUser1->getId(),
                        $teammate->getId(),
                        $outOfTeamUser2->getId(),
                    ],
                ],
                UpdateParams::create()
            );
        } catch (Forbidden $e) {
            $forbiddenEx = $e;
        }

        $this->assertInstanceOf(Forbidden::class, $forbiddenEx, 'Expected Forbidden (403) when adding a new out-of-team user to assignedUsers.');
        $this->assertSame(403, $forbiddenEx->getCode());

        // Reload from MariaDB to prove the rejected out-of-team user was NOT persisted to entity_user.
        $reloadedTask = $this->getEntityManager()
            ->getRDBRepositoryByClass(Task::class)
            ->getById($task->getId());

        $this->assertNotNull($reloadedTask);
        $reloadedTask->loadLinkMultipleField(Field::ASSIGNED_USERS);
        $this->assertEqualsCanonicalizing(
            [$outOfTeamUser1->getId(), $teammate->getId()],
            $reloadedTask->getLinkMultipleIdList(Field::ASSIGNED_USERS),
            'Rejected out-of-team user must not be persisted to entity_user after Forbidden.'
        );
        } finally {
            if ($metadataSaved) {
                $this->authenticate();
                $cleanupMeta = $this->getMetadata();
                $cleanupMeta->clearChanges();
                $cleanupMeta->delete('entityDefs', Task::ENTITY_TYPE, ['fields.' . Field::ASSIGNED_USERS, 'links.' . Field::ASSIGNED_USERS]);
                $cleanupMeta->save();
                $this->getDataManager()->clearCache();
            }
        }
    }

    /**
     * Regression test for commit 3b3f2c85ba: Text filter ACL excludes forbidden fields from search.
     *
     * Account's textFilterFields include name, emailAddress, and phoneNumber. A user denied
     * read access on Account.emailAddress and Account.phoneNumber must NOT be able to match
     * records by probing secret values in those forbidden fields via textFilter, while searching
     * by the permitted name field continues to match.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testTextFilterAclExcludesForbiddenFieldsFromSearch(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Public Acme Corporation',
            Field::EMAIL_ADDRESS => 'secret-oracle-9941@private.example',
            Field::PHONE_NUMBER => '+15550199410',
        ]);

        $this->createUser('restricted-searcher', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Field::EMAIL_ADDRESS => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                    Field::PHONE_NUMBER => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->createUser('unrestricted-searcher', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        // Control: unrestricted user matches by emailAddress and phoneNumber via textFilter.
        $this->authenticate('unrestricted-searcher');

        $accountServiceUnrestricted = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $controlEmailList = $accountServiceUnrestricted->find(
            SearchParams::create()->withTextFilter('secret-oracle-9941')
        );
        $this->assertSame(1, $controlEmailList->getTotal());

        $controlPhoneList = $accountServiceUnrestricted->find(
            SearchParams::create()->withTextFilter('5550199410')
        );
        $this->assertSame(1, $controlPhoneList->getTotal());

        // Restricted user: probing forbidden emailAddress or phoneNumber must yield 0 results.
        $this->authenticate('restricted-searcher');

        $accountServiceRestricted = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $byForbiddenEmail = $accountServiceRestricted->find(
            SearchParams::create()->withTextFilter('secret-oracle-9941')
        );
        $this->assertSame(0, $byForbiddenEmail->getTotal());
        $this->assertCount(0, $byForbiddenEmail->getCollection());

        $byForbiddenPhone = $accountServiceRestricted->find(
            SearchParams::create()->withTextFilter('5550199410')
        );
        $this->assertSame(0, $byForbiddenPhone->getTotal());
        $this->assertCount(0, $byForbiddenPhone->getCollection());

        // Searching by the permitted name field still returns the Account.
        $byAllowedName = $accountServiceRestricted->find(
            SearchParams::create()->withTextFilter('Public Acme')
        );
        $this->assertSame(1, $byAllowedName->getTotal());

        $matchedIds = [];

        foreach ($byAllowedName->getCollection() as $matched) {
            $matchedIds[] = $matched->getId();
            $this->assertFalse(
                $matched->has(Field::EMAIL_ADDRESS),
                'Forbidden emailAddress must be stripped from list result.'
            );
            $this->assertFalse(
                $matched->has(Field::PHONE_NUMBER),
                'Forbidden phoneNumber must be stripped from list result.'
            );
        }

        $this->assertSame([$account->getId()], $matchedIds);

        // Direct read() must likewise withhold forbidden fields.
        $readAccount = $accountServiceRestricted->read($account->getId(), ReadParams::create())->getEntity();
        $this->assertFalse($readAccount->has(Field::EMAIL_ADDRESS));
        $this->assertFalse($readAccount->has(Field::PHONE_NUMBER));

        // Explicit WhereType::CONTAINS oracle probing against forbidden emailAddress / phoneNumber
        // MUST fail closed via Where\Checker (wrapped as BadRequest 400 with Forbidden previous).
        foreach ([
            Field::EMAIL_ADDRESS => 'secret-oracle-9941',
            Field::PHONE_NUMBER => '5550199410',
        ] as $forbiddenAttr => $probeValue) {
            $whereEx = null;
            try {
                $accountServiceRestricted->find(
                    SearchParams::create()->withWhere(
                        WhereItem::fromRaw([
                            'type' => WhereType::CONTAINS,
                            'attribute' => $forbiddenAttr,
                            'value' => $probeValue,
                        ])
                    )
                );
            } catch (BadRequest $e) {
                $whereEx = $e;
            }
            $this->assertInstanceOf(
                BadRequest::class,
                $whereEx,
                "Explicit WhereType::CONTAINS on forbidden {$forbiddenAttr} must throw BadRequest (400)."
            );
            $this->assertSame(400, $whereEx->getCode());
            $this->assertInstanceOf(
                Forbidden::class,
                $whereEx->getPrevious(),
                "BadRequest on forbidden {$forbiddenAttr} WhereItem must wrap Forbidden (403)."
            );
        }

        // Positive control: explicit WhereType::CONTAINS on permitted Account.name still returns the record.
        $allowedWhereFound = $accountServiceRestricted->find(
            SearchParams::create()->withWhere(
                WhereItem::fromRaw([
                    'type' => WhereType::CONTAINS,
                    'attribute' => Field::NAME,
                    'value' => 'Public Acme',
                ])
            )
        );
        $allowedWhereIds = [];
        foreach ($allowedWhereFound->getCollection() as $row) {
            $allowedWhereIds[] = $row->getId();
        }
        $this->assertSame([$account->getId()], $allowedWhereIds);

        // Negative field-level write ACL: update() must persist permitted name while silently stripping
        // forbidden emailAddress and phoneNumber so MariaDB retains the original values.
        $accountServiceRestricted->update(
            $account->getId(),
            (object) [
                Field::NAME => 'Public Acme Corporation Updated',
                Field::EMAIL_ADDRESS => 'hijacked-by-restricted@attacker.example',
                Field::PHONE_NUMBER => '+19998887777',
            ],
            UpdateParams::create()
        );

        $this->authenticate('unrestricted-searcher');

        $accountAfterRestrictedUpdate = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class)
            ->read($account->getId(), ReadParams::create())
            ->getEntity();

        $this->assertSame('Public Acme Corporation Updated', $accountAfterRestrictedUpdate->get(Field::NAME));
        $this->assertSame(
            'secret-oracle-9941@private.example',
            $accountAfterRestrictedUpdate->get(Field::EMAIL_ADDRESS)
        );
        $this->assertSame(
            '+15550199410',
            $accountAfterRestrictedUpdate->get(Field::PHONE_NUMBER)
        );
    }

    /**
     * Regression test for commit 287ffb306f: Note-attached Attachment access enforces parent stream/read ACL.
     *
     * Verifies both:
     * 1. A user with Account read=all but stream=no cannot read an Attachment on a Note parented
     *    to that Account (core defect fixed by 287ffb306f).
     * 2. A user in Team B with read=team, stream=team cannot read a Note Attachment on a Team A
     *    Account, whereas a Team A user with read=team, stream=team can read it.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNoteAttachmentAccessEnforcesParentStreamAndReadAcl(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Stream Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Stream Team B']);

        $poster = $this->createUser('note-poster');

        $this->createUser([
            User::FIELD_USER_NAME => 'read-only-no-stream',
            'lastName' => 'NoStream',
            'defaultTeamId' => $teamA->getId(),
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'other-team-user',
            'lastName' => 'TeamBUser',
            'defaultTeamId' => $teamB->getId(),
            'teamsIds' => [$teamB->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                    Table::ACTION_STREAM => Table::LEVEL_TEAM,
                ],
            ],
        ]);

        $sameTeamUser = $this->createUser([
            User::FIELD_USER_NAME => 'same-team-stream-user',
            'lastName' => 'TeamAUser',
            'defaultTeamId' => $teamA->getId(),
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                    Table::ACTION_STREAM => Table::LEVEL_TEAM,
                ],
            ],
        ]);
        $sameTeamUserId = $sameTeamUser->getId();

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Team A Confidential Account',
            'teamsIds' => [$teamA->getId()],
        ]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($account)
            ->setType(Note::TYPE_POST)
            ->setPost('Confidential stream post');
        $em->saveEntity($note, [SaveOption::CREATED_BY_ID => $poster->getId()]);

        $attachment = $em->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('confidential.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('attachments')
            ->setParent($note)
            ->setContents('secret attachment payload');
        $em->saveEntity($attachment, [SaveOption::CREATED_BY_ID => $poster->getId()]);

        $accountId = $account->getId();
        $attachmentId = $attachment->getId();

        // User with read=all but stream=no on Account MUST be denied Attachment read.
        $this->authenticate('read-only-no-stream');

        $freshAccount = $this->getEntityManager()->getRDBRepositoryByClass(Account::class)->getById($accountId);
        $freshAttachment = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);

        $this->assertNotNull($freshAccount);
        $this->assertNotNull($freshAttachment);

        $aclNoStream = $this->getContainer()->getByClass(Acl::class);
        $this->assertTrue($aclNoStream->checkEntityRead($freshAccount));
        $this->assertFalse($aclNoStream->checkEntityStream($freshAccount));
        $this->assertFalse($aclNoStream->checkEntityRead($freshAttachment));
        $this->assertAttachmentGetEntityForbidden($attachmentId);
        $this->assertAttachmentGetFileForbidden($attachmentId);

        // User in Team B with read=team, stream=team MUST be denied Attachment read & download.
        $this->authenticate('other-team-user');

        $freshAccount = $this->getEntityManager()->getRDBRepositoryByClass(Account::class)->getById($accountId);
        $freshAttachment = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);

        $this->assertNotNull($freshAccount);
        $this->assertNotNull($freshAttachment);

        $aclTeamB = $this->getContainer()->getByClass(Acl::class);
        $this->assertFalse($aclTeamB->checkEntityRead($freshAccount));
        $this->assertFalse($aclTeamB->checkEntityRead($freshAttachment));
        $this->assertAttachmentGetEntityForbidden($attachmentId);
        $this->assertAttachmentGetFileForbidden($attachmentId);

        // User in Team A with read=team, stream=team MUST be allowed to read & download Attachment via GetFile.
        $this->authenticate('same-team-stream-user');

        $freshAccount = $this->getEntityManager()->getRDBRepositoryByClass(Account::class)->getById($accountId);
        $freshAttachment = $this->getEntityManager()->getRDBRepositoryByClass(Attachment::class)->getById($attachmentId);

        $this->assertNotNull($freshAccount);
        $this->assertNotNull($freshAttachment);

        $aclTeamA = $this->getContainer()->getByClass(Acl::class);
        $this->assertTrue($aclTeamA->checkEntityRead($freshAccount));
        $this->assertTrue($aclTeamA->checkEntityStream($freshAccount));
        $this->assertTrue($aclTeamA->checkEntityRead($freshAttachment));

        $fetchedAttachment = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Attachment::class)
            ->getEntity($attachmentId);

        $this->assertNotNull($fetchedAttachment);
        $this->assertSame($attachmentId, $fetchedAttachment->getId());
        $this->assertAttachmentGetFileReturnsPayload($attachmentId, 'secret attachment payload', 'confidential.txt');

        // Note::TARGET_TEAMS and Note::TARGET_USERS Attachment access boundaries (no parent entity).
        $this->authenticate();
        $emTarget = $this->getEntityManager();

        $teamsNote = $emTarget->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setPost('Team A targeted attachment post');
        $teamsNote->set('targetType', Note::TARGET_TEAMS);
        $teamsNote->set('teamsIds', [$teamA->getId()]);
        $emTarget->saveEntity($teamsNote, [SaveOption::CREATED_BY_ID => $poster->getId()]);

        $teamsAttachment = $emTarget->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('team-a-secret.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('attachments')
            ->setParent($teamsNote)
            ->setContents('team-a-target-payload');
        $emTarget->saveEntity($teamsAttachment, [SaveOption::CREATED_BY_ID => $poster->getId()]);
        $teamsAttachmentId = $teamsAttachment->getId();

        $usersNote = $emTarget->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setPost('Direct user targeted attachment post');
        $usersNote->set('targetType', Note::TARGET_USERS);
        $usersNote->set('usersIds', [$sameTeamUserId]);
        $emTarget->saveEntity($usersNote, [SaveOption::CREATED_BY_ID => $poster->getId()]);

        $usersAttachment = $emTarget->getRDBRepositoryByClass(Attachment::class)->getNew()
            ->setName('direct-user-secret.txt')
            ->setType('text/plain')
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField('attachments')
            ->setParent($usersNote)
            ->setContents('direct-user-target-payload');
        $emTarget->saveEntity($usersAttachment, [SaveOption::CREATED_BY_ID => $poster->getId()]);
        $usersAttachmentId = $usersAttachment->getId();

        // User in Team B MUST be denied BOTH TARGET_TEAMS (Team A) and TARGET_USERS (same-team-stream-user).
        $this->authenticate('other-team-user');
        $this->assertAttachmentGetEntityForbidden($teamsAttachmentId);
        $this->assertAttachmentGetFileForbidden($teamsAttachmentId);
        $this->assertAttachmentGetEntityForbidden($usersAttachmentId);
        $this->assertAttachmentGetFileForbidden($usersAttachmentId);

        // Target Team A / target user MUST succeed via both getEntity() and GetFile::process().
        $this->authenticate('same-team-stream-user');
        $this->assertAttachmentGetFileReturnsPayload($teamsAttachmentId, 'team-a-target-payload', 'team-a-secret.txt');
        $this->assertAttachmentGetFileReturnsPayload($usersAttachmentId, 'direct-user-target-payload', 'direct-user-secret.txt');
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function assertAttachmentGetEntityForbidden(string $attachmentId): void
    {
        $forbiddenEx = null;

        try {
            $this->getContainer()
                ->getByClass(ServiceContainer::class)
                ->getByClass(Attachment::class)
                ->getEntity($attachmentId);
        } catch (Forbidden $e) {
            $forbiddenEx = $e;
        }

        $this->assertInstanceOf(Forbidden::class, $forbiddenEx, 'Expected Forbidden (403) from Attachment record service getEntity().');
        $this->assertSame(403, $forbiddenEx->getCode());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function assertAttachmentGetFileForbidden(string $attachmentId): void
    {
        $forbiddenEx = null;
        $response = null;

        try {
            $request = $this->createRequest(
                method: Method::GET,
                routeParams: ['id' => $attachmentId],
                resourcePath: '/Attachment/file/' . $attachmentId,
            );
            $response = $this->getInjectableFactory()->create(GetFile::class)->process($request);
        } catch (Forbidden $e) {
            $forbiddenEx = $e;
        }

        $this->assertInstanceOf(Forbidden::class, $forbiddenEx, 'Expected Forbidden (403) from Attachment GetFile::process().');
        $this->assertSame(403, $forbiddenEx->getCode());
        $this->assertNull($response, 'Denied GetFile::process() must not return a file response.');
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    private function assertAttachmentGetFileReturnsPayload(
        string $attachmentId,
        string $expectedBody,
        string $expectedFilename,
    ): void {
        $request = $this->createRequest(
            method: Method::GET,
            routeParams: ['id' => $attachmentId],
            resourcePath: '/Attachment/file/' . $attachmentId,
        );
        $response = $this->getInjectableFactory()->create(GetFile::class)->process($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($expectedBody, (string) $response->getBody());
        $disposition = $response->getHeader('Content-Disposition');
        $this->assertIsString($disposition);
        $this->assertStringContainsString($expectedFilename, $disposition);
    }
}
