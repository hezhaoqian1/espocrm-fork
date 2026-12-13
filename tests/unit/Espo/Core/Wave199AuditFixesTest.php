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

namespace tests\unit\Espo\Core;

use Closure;
use Espo\Classes\Record\Team\DeletedRestorer as TeamDeletedRestorer;
use Espo\Classes\Record\User\DeletedRestorer as UserDeletedRestorer;
use Espo\Classes\RecordHooks\Team\AfterDelete as TeamAfterDeleteHook;
use Espo\Classes\Select\Email\Helpers\JoinHelper;
use Espo\Classes\Select\Email\Where\ItemConverters\InFolder;
use Espo\Core\Acl;
use Espo\Core\Acl\AccessChecker\AccessCheckerFactory;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\Events\UserRoleUpdate;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Map\MapFactory;
use Espo\Core\Acl\OwnerUserFieldProvider;
use Espo\Core\Acl\OwnershipChecker\OwnershipCheckerFactory;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\Acl\Table\TableFactory;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\DataManager;
use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\Field\LinkMultipleItem;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Event\EventDispatcher;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\System\SystemState;
use Espo\Entities\Email;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\Hooks\Team\ClearAclCache as TeamClearAclCacheHook;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Hooks\Account\Contacts as AccountContactsHook;
use Espo\Modules\Crm\Hooks\Contact\Accounts as ContactAccountsHook;
use Espo\Modules\Crm\Tools\Meeting\Service as MeetingService;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\User\UserUtil;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Wave #199: Closure of QA live-radar security & data-loss bugs
 * BUG-33 (Meeting/Call getAttendees swapped ACL args),
 * BUG-04 (Email Sent folder groupStatusFolder typo),
 * BUG-14 (User delete/restore 2FA wiped),
 * BUG-13 (Team delete/restore stale ACL cache),
 * BUG-09 (Account delete Contact dangling FK),
 * plus Import::transformIntString() zero-padded CSV BC.
 */
class Wave199AuditFixesTest extends TestCase
{
    public function testMeetingServiceGetAttendeesFixesSwappedAclFieldArgsAndEnforcesLinkAcl(): void
    {
        $meeting = $this->createMock(Meeting::class);
        $meeting->method('getId')->willReturn('m-1');

        $userAttendee = new CoreEntity(User::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::VARCHAR],
                Field::NAME => ['type' => Entity::VARCHAR],
                Field::EMAIL_ADDRESS => ['type' => Entity::VARCHAR],
            ],
        ], $this->createMock(EntityManager::class));
        $userAttendee->set(Attribute::ID, 'u-att');

        $contactAttendee = new CoreEntity(Contact::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::VARCHAR],
                Field::NAME => ['type' => Entity::VARCHAR],
                Field::EMAIL_ADDRESS => ['type' => Entity::VARCHAR],
            ],
        ], $this->createMock(EntityManager::class));
        $contactAttendee->set(Attribute::ID, 'c-secret');

        $fetchedLinks = [];

        $makeRel = function (string $link, array $items) use (&$fetchedLinks): RDBRelation {
            $relSb = $this->createMock(RDBRelationSelectBuilder::class);
            $relSb->method('order')->willReturnSelf();
            $relSb->method('find')->willReturnCallback(static function () use (&$fetchedLinks, $link, $items): EntityCollection {
                $fetchedLinks[] = $link;

                return new EntityCollection($items);
            });

            $rel = $this->createMock(RDBRelation::class);
            $rel->method('select')->willReturn($relSb);
            $rel->method('order')->willReturn($relSb);
            $rel->method('find')->willReturnCallback(static function () use (&$fetchedLinks, $link, $items): EntityCollection {
                $fetchedLinks[] = $link;

                return new EntityCollection($items);
            });

            return $rel;
        };

        $meetingRepo = $this->createMock(RDBRepository::class);
        $meetingRepo->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use ($makeRel, $userAttendee, $contactAttendee): RDBRelation {
                return match ($link) {
                    Meeting::LINK_USERS => $makeRel($link, [$userAttendee]),
                    Meeting::LINK_CONTACTS => $makeRel($link, [$contactAttendee]),
                    default => $makeRel($link, []),
                };
            }
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static fn (?string $type, array $data): EntityCollection => new EntityCollection($data, $type)
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(Meeting::ENTITY_TYPE, 'm-1')->willReturn($meeting);
        $em->method('getRDBRepository')->with(Meeting::ENTITY_TYPE)->willReturn($meetingRepo);
        $em->method('getCollectionFactory')->willReturn($collectionFactory);

        // Simulate BUG-33: Meeting.contacts field is FORBIDDEN (read=no), Meeting.leads link is FORBIDDEN.
        // Notice: with the buggy swapped call checkField($item, $entityType), checkField('contacts', 'Meeting')
        // returns true because 'contacts' is not a scope with forbidden field 'Meeting'!
        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !($scope === Meeting::ENTITY_TYPE && $field === Meeting::LINK_CONTACTS)
        );
        $acl->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link): bool => !($scope === Meeting::ENTITY_TYPE && $link === Meeting::LINK_LEADS)
        );

        $service = new MeetingService(
            $this->createMock(User::class),
            $em,
            $this->createMock(HookManager::class),
            $acl,
            $this->createMock(Metadata::class),
        );

        $result = $service->getAttendees(Meeting::ENTITY_TYPE, 'm-1');

        $this->assertSame(
            [Meeting::LINK_USERS],
            $fetchedLinks,
            'QA BUG-33: Meeting\\Service::getAttendees() must call acl->checkField($entityType, $link) (NOT swapped) and acl->checkLink($entityType, $link).'
        );
        $this->assertCount(1, $result->getCollection());
    }

    public function testEmailInFolderConvertSentUsesGroupStatusFolderInsteadOfGroupFolderId(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $relSb = $this->createMock(RDBRelationSelectBuilder::class);
        $relSb->method('find')->willReturn(new EntityCollection([]));

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('select')->willReturn($relSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRelation')->willReturn($rel);

        $joinHelper = $this->createMock(JoinHelper::class);
        $converter = new InFolder($user, $em, $joinHelper);

        $qb = new OrmSelectBuilder();
        $qb->from(Email::ENTITY_TYPE);

        $whereItem = $converter->convert($qb, WhereItem::fromRaw([
            'type' => 'inFolder',
            'attribute' => 'folderId',
            'value' => 'sent',
        ]));

        $raw = $whereItem->getRaw();
        $json = json_encode($raw);
        $this->assertIsString($json);

        $this->assertStringNotContainsString(
            '"groupFolderId!=":"' . Email::GROUP_STATUS_FOLDER_TRASH . '"',
            $json,
            'QA BUG-04: InFolder::convertSent() must NOT compare groupFolderId against Email::GROUP_STATUS_FOLDER_TRASH.'
        );
        $this->assertStringContainsString(
            '"groupStatusFolder!=":"' . Email::GROUP_STATUS_FOLDER_TRASH . '"',
            $json,
            'QA BUG-04: InFolder::convertSent() must filter on groupStatusFolder != Trash (with NULL-safe OR groupStatusFolder IS NULL).'
        );
        $this->assertStringContainsString(
            '"groupStatusFolder":null',
            $json,
            'QA BUG-04: InFolder::convertSent() must include groupStatusFolder IS NULL so SQL 3VL never drops active group-folder sent emails.'
        );
    }

    public function testUserDeletedRestorerAtomicallyRestoresSoftDeletedUserDataPreserving2FA(): void
    {
        $deletedUser = $this->createMock(User::class);
        $deletedUser->method('getId')->willReturn('u-2fa');

        $deletedUserData = $this->createMock(UserData::class);
        $deletedUserData->method('getId')->willReturn('ud-2fa');

        $events = [];

        $defaultRestorer = $this->createMock(DefaultRestorer::class);
        $defaultRestorer->expects($this->once())
            ->method('restore')
            ->with($deletedUser)
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'restore_user';
            });

        $userUtil = $this->createMock(UserUtil::class);
        $userUtil->method('checkExists')->with($deletedUser)->willReturn(false);

        $restorer = new UserDeletedRestorer($defaultRestorer, $userUtil);
        $this->assertInstanceOf(
            EntityManagerAware::class,
            $restorer,
            'QA BUG-14: Classes\\Record\\User\\DeletedRestorer must implement Di\\EntityManagerAware (preserving 2-arg constructor BC).'
        );

        $activeSb = $this->createMock(RDBSelectBuilder::class);
        $activeSb->method('findOne')->willReturn(null);

        $deletedSb = $this->createMock(RDBSelectBuilder::class);
        $deletedSb->method('findOne')->willReturn($deletedUserData);

        $userDataRepo = $this->createMock(RDBRepository::class);
        $userDataRepo->method('where')->willReturn($activeSb);
        $userDataRepo->method('clone')->willReturn($deletedSb);
        $userDataRepo->expects($this->once())
            ->method('restoreDeleted')
            ->with('ud-2fa')
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'restore_user_data';
            });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(static function (Closure $fn) use (&$events): mixed {
                $events[] = 'tx:start';
                $res = $fn();
                $events[] = 'tx:commit';

                return $res;
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(UserData::class)->willReturn($userDataRepo);

        $restorer->setEntityManager($em);
        $restorer->restore($deletedUser);

        $this->assertSame(
            ['tx:start', 'restore_user', 'restore_user_data', 'tx:commit'],
            $events,
            'QA BUG-14: Restoring a soft-deleted User must atomically restore soft-deleted UserData so 2FA settings are never wiped.'
        );
    }

    public function testTeamDeleteAndRestoreInvalidateDiskAndInMemoryAclCaches(): void
    {
        // Part A: recordDefs/Team.json must declare both afterDeleteHookClassNameList and deletedRestorerClassName.
        $teamRecordDefsPath = 'application/Espo/Resources/metadata/recordDefs/Team.json';
        $json = file_get_contents($teamRecordDefsPath);
        $this->assertIsString($json);
        $defs = json_decode($json, true);
        $this->assertIsArray($defs);

        $this->assertNotEmpty(
            $defs['afterDeleteHookClassNameList'] ?? [],
            'QA BUG-13: recordDefs/Team.json must declare afterDeleteHookClassNameList to invalidate ACL caches on Team deletion.'
        );
        $this->assertNotEmpty(
            $defs['deletedRestorerClassName'] ?? null,
            'QA BUG-13: recordDefs/Team.json must declare deletedRestorerClassName to invalidate ACL caches on Team restoration.'
        );

        // Part B: Clearer::clearForAllInternalUsers() must dispatch UserRoleUpdate('*') so AclManager clears in-memory tableHashMap!
        $dispatchedEvents = [];
        $subscribers = [];
        $dispatcher = $this->createMock(EventDispatcher::class);
        $dispatcher->method('subscribe')->willReturnCallback(
            static function (string $className, callable $cb) use (&$subscribers): void {
                $subscribers[$className][] = $cb;
            }
        );
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (object $event) use (&$subscribers, &$dispatchedEvents): void {
                if ($event instanceof UserRoleUpdate) {
                    $dispatchedEvents[] = $event->userId;
                }

                foreach ($subscribers[$event::class] ?? [] as $cb) {
                    $cb($event);
                }
            }
        );

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->exactly(2))->method('removeInDir');

        $systemState = $this->createMock(SystemState::class);
        $systemState->expects($this->once())->method('bumpVersionNumber');

        $clearer = new AclCacheClearer(
            $fileManager,
            $this->createMock(EntityManager::class),
            $systemState,
            $dispatcher,
        );

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-team-member');
        $user->method('getScopes')->willReturn(null);

        $tableCreateCount = 0;
        $tableFactory = $this->createMock(TableFactory::class);
        $tableFactory->method('create')->willReturnCallback(function () use (&$tableCreateCount): Table {
            $tableCreateCount++;

            return $this->createMock(Table::class);
        });

        $aclManager = new AclManager(
            $this->createMock(AccessCheckerFactory::class),
            $this->createMock(OwnershipCheckerFactory::class),
            $tableFactory,
            $this->createMock(MapFactory::class),
            $this->createMock(GlobalRestriction::class),
            $this->createMock(OwnerUserFieldProvider::class),
            $this->createMock(EntityManager::class),
            $dispatcher,
        );

        $aclManager->getLevel($user, 'Account', Table::ACTION_READ);
        $this->assertSame(1, $tableCreateCount);

        $clearer->clearForAllInternalUsers();
        $this->assertContains(
            '*',
            $dispatchedEvents,
            'QA BUG-13: Clearer::clearForAllInternalUsers() must dispatch UserRoleUpdate("*") to evict in-memory AclManager cache.'
        );

        $aclManager->getLevel($user, 'Account', Table::ACTION_READ);
        $this->assertSame(
            2,
            $tableCreateCount,
            'QA BUG-13: AclManager must rebuild user ACL Table after clearForAllInternalUsers() instead of serving stale in-memory tableHashMap.'
        );

        // Part C: Verify Team AfterDelete, DeletedRestorer, and AfterRemove hooks all invoke Clearer + DataManager.
        $mockClearer = $this->createMock(AclCacheClearer::class);
        $mockClearer->expects($this->exactly(3))->method('clearForAllInternalUsers');
        $mockDataManager = $this->createMock(DataManager::class);
        $mockDataManager->expects($this->exactly(3))->method('updateCacheTimestamp');
        $mockDefRestorer = $this->createMock(DefaultRestorer::class);
        $mockDefRestorer->expects($this->once())->method('restore');

        $team = $this->createMock(Team::class);
        (new TeamAfterDeleteHook($mockClearer, $mockDataManager))->process($team, DeleteParams::create());
        (new TeamDeletedRestorer($mockDefRestorer, $mockClearer, $mockDataManager))->restore($team);
        (new TeamClearAclCacheHook($mockClearer, $mockDataManager))->afterRemove($team, RemoveOptions::fromAssoc([]));
    }

    public function testAccountDeleteClearsOrPromotesContactPrimaryAccountIdAndSetPrimarySkipsDeletedAccount(): void
    {
        $em = $this->createMock(EntityManager::class);
        $hook = new AccountContactsHook($em);

        $this->assertInstanceOf(
            AfterRemove::class,
            $hook,
            'QA BUG-09: Modules\\Crm\\Hooks\\Account\\Contacts must implement AfterRemove to clear/promote Contact.accountId on Account deletion.'
        );

        // Contact 1 only linked to deleted acc-A -> accountId becomes null.
        // Contact 2 linked to deleted acc-A and active acc-B -> accountId promoted to acc-B.
        $contact1 = new CoreEntity(Contact::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::VARCHAR],
                Contact::ATTR_ACCOUNT_ID => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN],
            ],
        ], $em);
        $contact1->set(Attribute::ID, 'c-1');
        $contact1->set(Contact::ATTR_ACCOUNT_ID, 'acc-A');

        $contact2 = new CoreEntity(Contact::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::VARCHAR],
                Contact::ATTR_ACCOUNT_ID => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN],
            ],
        ], $em);
        $contact2->set(Attribute::ID, 'c-2');
        $contact2->set(Contact::ATTR_ACCOUNT_ID, 'acc-A');

        $accountB = $this->createMock(Account::class);
        $accountB->method('getId')->willReturn('acc-B');
        $accountB->method('get')->with(Field::NAME)->willReturn('Active Corp B');

        $batchCall = 0;
        $contactSb = $this->createMock(RDBSelectBuilder::class);
        $contactSb->method('where')->willReturnSelf();
        $contactSb->method('order')->willReturnSelf();
        $contactSb->method('limit')->willReturnSelf();
        $contactSb->method('find')->willReturnCallback(static function () use (&$batchCall, $contact1, $contact2): EntityCollection {
            $batchCall++;

            return $batchCall === 1
                ? new EntityCollection([$contact1, $contact2], Contact::ENTITY_TYPE)
                : new EntityCollection([], Contact::ENTITY_TYPE);
        });

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('where')->willReturn($contactSb);
        $contactRepo->method('select')->willReturn($contactSb);

        $em->method('getRDBRepository')->with(Contact::ENTITY_TYPE)->willReturn($contactRepo);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $contactRepo
        );

        $em->method('getRelation')->willReturnCallback(function (Entity $e, string $link) use ($accountB): RDBRelation {
            $relSb = $this->createMock(RDBRelationSelectBuilder::class);
            $relSb->method('where')->willReturnSelf();
            $relSb->method('order')->willReturnSelf();
            $relSb->method('findOne')->willReturn($e->getId() === 'c-2' ? $accountB : null);

            $rel = $this->createMock(RDBRelation::class);
            $rel->method('select')->willReturn($relSb);
            $rel->method('where')->willReturn($relSb);

            return $rel;
        });

        $savedContacts = [];
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$savedContacts): void {
            $savedContacts[$e->getId()] = $e->get(Contact::ATTR_ACCOUNT_ID);
        });

        $deletedAccount = $this->createMock(Account::class);
        $deletedAccount->method('getId')->willReturn('acc-A');

        $hook->afterRemove($deletedAccount, RemoveOptions::fromAssoc([]));

        $this->assertArrayHasKey('c-1', $savedContacts);
        $this->assertNull($savedContacts['c-1'], 'QA BUG-09: Deleting primary Account must clear Contact.accountId when no other active Account exists.');
        $this->assertSame('acc-B', $savedContacts['c-2'] ?? null, 'QA BUG-09: Deleting primary Account must promote next active linked Account to Contact.accountId.');

        // Part B: Contact\Accounts::beforeSave() must NOT promote a soft-deleted Account ID from accountsIds.
        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => $id === 'acc-B' ? $accountB : null
        );
        $contactAccountsHook = new ContactAccountsHook($em2);

        $contact3 = $this->createMock(Contact::class);
        $contact3->method('isAttributeChanged')->willReturnCallback(
            static fn (string $attr): bool => $attr === Contact::FIELD_ACCOUNTS . 'Ids'
        );
        $contact3->method('getAccount')->willReturn(null);
        $contact3->method('getAccountsLinkMultiple')->willReturn(
            LinkMultiple::create([
                LinkMultipleItem::create('acc-deleted')->withName('Deleted Corp'),
                LinkMultipleItem::create('acc-B')->withName('Active Corp B'),
            ])
        );

        $promotedId = null;
        $contact3->expects($this->once())->method('setAccount')->willReturnCallback(
            static function (mixed $link) use (&$promotedId, $contact3): Contact {
                $promotedId = $link?->getId();

                return $contact3;
            }
        );

        $contactAccountsHook->beforeSave($contact3, SaveOptions::fromAssoc([]));
        $this->assertSame('acc-B', $promotedId, 'QA BUG-09: Contact\\Accounts::setPrimary() must skip deleted Account IDs and promote first active Account.');
    }

    public function testImportIntParsingAcceptsZeroPaddedCsvIntegersWhilePreservingStrictRejection(): void
    {
        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetField')->willReturn(null);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $import = new Import(
            $this->createMock(AclManager::class),
            $em,
            $this->createMock(Metadata::class),
            $this->createMock(User::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(ServiceContainer::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $this->createMock(SystemRestriction::class),
            $this->createMock(AssignmentCheckerManager::class),
            $this->createMock(AssignmentCheckerHelper::class),
            $this->createMock(InjectableFactory::class),
            $this->createMock(SelectBuilderFactory::class),
        );
        $import->setParams(ImportParams::create()->withDecimalMark('.'));

        $parseValue = new ReflectionMethod(Import::class, 'parseValue');
        $entity = new CoreEntity('Account', [
            'attributes' => [
                'employees' => ['type' => Entity::INT],
            ],
        ], $em);

        // Zero-padded CSV integers must be accepted (BC with intval() while rejecting overflow/scientific/newlines).
        try {
            $parsed007 = $parseValue->invoke($import, $entity, 'employees', '007');
        } catch (ValidationError $e) {
            $this->fail('Import Entity::INT must accept zero-padded CSV integer "007": ' . $e->getMessage());
        }
        $this->assertSame(7, $parsed007);
        $this->assertSame(-7, $parseValue->invoke($import, $entity, 'employees', '-007'));
        $this->assertSame(7, $parseValue->invoke($import, $entity, 'employees', '+007'));
        $this->assertSame(0, $parseValue->invoke($import, $entity, 'employees', '000'));
        $this->assertSame(0, $parseValue->invoke($import, $entity, 'employees', '-000'));

        // Still rejects invalid inputs!
        foreach (['1e5', "007\n", '99999999999999999999999'] as $bad) {
            $caught = false;
            try {
                $parseValue->invoke($import, $entity, 'employees', $bad);
            } catch (ValidationError) {
                $caught = true;
            }
            $this->assertTrue($caught, "Must still reject invalid integer '{$bad}'.");
        }
    }
}
