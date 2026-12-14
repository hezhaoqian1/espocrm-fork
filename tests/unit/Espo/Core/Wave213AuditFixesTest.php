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
use Espo\Classes\Record\Pipeline\DeletedRestorer as PipelineDeletedRestorer;
use Espo\Classes\Record\PipelineStage\DeletedRestorer as PipelineStageDeletedRestorer;
use Espo\Core\Acl;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\DataManager;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Output\FilterProvider;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Hooks\Team\ClearAclCache as TeamClearAclCache;
use Espo\Hooks\User\ClearAclCache as UserClearAclCache;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Hooks\Account\Contacts as AccountContactsHook;
use Espo\Modules\Crm\Hooks\Contact\Accounts as ContactAccountsHook;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\RDBMapper;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Relation\RDBRelations;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Services\Attachment as AttachmentRecordService;
use Espo\Tools\Pipeline\CacheClearer as PipelineCacheClearer;
use Espo\Tools\Pipeline\MoveService as PipelineMoveService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * Wave #213 TDD regressions closing QA [08:36] Wave #211 Red-Team Audit (1 HIGH / 3 MEDIUM)
 * and Wave #211 Strict Quality Auditor d5244779 (#1/#2/#3):
 * 1. Modules/Crm/Hooks/{Account/Contacts,Contact/Accounts}: remove one-shot $restored guard so
 *    hook rollback callbacks are idempotent under LIFO TransactionManager::rollback() and win
 *    over inner RDBRepository::save() S1 callbacks after saveEntity() throws.
 * 2. ORM/BaseEntity & RDBRelations: treat explicit set($hasOneIdAttr, null) as cleared in
 *    hasClearedHasOneRelation(); support noJoin:true VARCHAR HAS_ONE ID attributes in
 *    isAttributeHasOneForeignId()/hasClearedHasOneRelation(); clear custom HAS_ONE foreign ID
 *    clearedMap entries when RDBRelations::set() assigns a new entity.
 * 3. Hooks/{Team,User}/ClearAclCache: register fetched-state rollback whenever !$hasFetchedDefaultTeam
 *    (even if $hasDefaultTeam is staged); restore/unload defaultTeamName on rollback; restore
 *    defaultTeamId without spuriously marking writtenMap via restoreLoadedAttributeNotWritten().
 * 4. Classes/Record/Pipeline{,Stage}/DeletedRestorer: sync Attribute::DELETED => false on normal
 *    (!$alreadyActive) restore paths and sync null liveOrder on $alreadyActive.
 */
class Wave213AuditFixesTest extends TestCase
{
    public function testCrmAccountContactHooksRollbackIsIdempotentUnderLifoOrder(): void
    {
        $contactDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Contact::ATTR_ACCOUNT_ID => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN],
                'accountsIds' => ['type' => Entity::JSON_ARRAY],
                'accountsNames' => ['type' => Entity::JSON_OBJECT],
                'accountsColumns' => ['type' => Entity::JSON_OBJECT],
            ],
            'relations' => [
                Contact::FIELD_ACCOUNT => ['type' => Entity::BELONGS_TO, 'entity' => Account::ENTITY_TYPE],
                Contact::FIELD_ACCOUNTS => ['type' => Entity::MANY_MANY, 'entity' => Account::ENTITY_TYPE],
            ],
        ];

        $rollbackCbs = [];
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('addAfterRollbackCallback')->willReturnCallback(
            static function (Closure $cb) use (&$rollbackCbs): void {
                $rollbackCbs[] = $cb;
            }
        );

        $nextRelSb = $this->createMock(RDBRelationSelectBuilder::class);
        $nextRelSb->method('select')->willReturnSelf();
        $nextRelSb->method('where')->willReturnSelf();
        $nextRelSb->method('order')->willReturnSelf();
        $nextRelSb->method('findOne')->willReturn(null);

        $relMock = $this->createMock(RDBRelation::class);
        $relMock->method('select')->willReturn($nextRelSb);

        // Simulate real RDBRepository::saveInternal(): captures S1 (post-hook mutation) as Callback #2, then throws!
        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRelation')->willReturn($relMock);
        $em->method('saveEntity')->willReturnCallback(
            static function (Entity $e) use (&$rollbackCbs): void {
                assert($e instanceof Contact);
                $dirtyS1 = $e->captureSaveState();
                $rollbackCbs[] = static function () use ($e, $dirtyS1): void {
                    $e->restoreSaveState($dirtyS1);
                };

                throw new RuntimeException('Simulated DB error inside saveEntity()');
            }
        );

        $acc1 = $this->createMock(Account::class);
        $acc1->method('getId')->willReturn('acc-1');
        $acc1->method('has')->with(Field::NAME)->willReturn(true);
        $acc1->method('get')->with(Field::NAME)->willReturn('Account One');

        // 1. Account\Contacts::afterUnrelate(): catch restores S0, then LIFO outer rollback runs Callback #2 (S1)
        //    followed by Callback #1 (S0) — clean S0 MUST win!
        $contact1 = new Contact(Contact::ENTITY_TYPE, $contactDefs, $em, $this->createMock(OrmHelper::class));
        $contact1->set([
            Attribute::ID => 'c-lifo-1',
            Contact::ATTR_ACCOUNT_ID => 'acc-1',
            'accountName' => 'Account One',
            'accountsIds' => ['acc-1', 'acc-2'],
        ]);
        $contact1->setAsFetched();

        $threw = false;
        try {
            (new AccountContactsHook($em))->afterUnrelate($acc1, 'contacts', $contact1, UnrelateOptions::fromAssoc([]));
        } catch (RuntimeException) {
            $threw = true;
        }
        $this->assertTrue($threw);
        $this->assertSame('acc-1', $contact1->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertCount(2, $rollbackCbs);

        // Drain callbacks in LIFO order (Callback #2 S1 runs first, then Callback #1 S0 runs last):
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertSame(
            'acc-1',
            $contact1->get(Contact::ATTR_ACCOUNT_ID),
            'QA [08:36] HIGH-1 / Auditor d5244779 #1: Account\\Contacts::afterUnrelate() rollback must be idempotent so S0 wins over inner S1 callback in LIFO rollback.'
        );
        $this->assertSame(['acc-1', 'acc-2'], $contact1->get('accountsIds'));

        // 2. Contact\Accounts::afterUnrelate(): same LIFO S0-wins invariant.
        $contact2 = new Contact(Contact::ENTITY_TYPE, $contactDefs, $em, $this->createMock(OrmHelper::class));
        $contact2->set([
            Attribute::ID => 'c-lifo-2',
            Contact::ATTR_ACCOUNT_ID => 'acc-1',
            'accountName' => 'Account One',
            'accountsIds' => ['acc-1'],
        ]);
        $contact2->setAsFetched();

        $threw2 = false;
        try {
            (new ContactAccountsHook($em))->afterUnrelate($contact2, Contact::FIELD_ACCOUNTS, $acc1, UnrelateOptions::fromAssoc([]));
        } catch (RuntimeException) {
            $threw2 = true;
        }
        $this->assertTrue($threw2);
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertSame(
            'acc-1',
            $contact2->get(Contact::ATTR_ACCOUNT_ID),
            'QA [08:36] HIGH-1: Contact\\Accounts::afterUnrelate() rollback must be idempotent under LIFO rollback.'
        );
        $this->assertSame(['acc-1'], $contact2->get('accountsIds'));

        // 3. Account\Contacts::afterRelate(): same LIFO S0-wins invariant.
        $contact3 = new Contact(Contact::ENTITY_TYPE, $contactDefs, $em, $this->createMock(OrmHelper::class));
        $contact3->set([
            Attribute::ID => 'c-lifo-3',
            Contact::ATTR_ACCOUNT_ID => null,
            'accountName' => null,
        ]);
        $contact3->setAsFetched();

        $threw3 = false;
        try {
            (new AccountContactsHook($em))->afterRelate($acc1, 'contacts', $contact3, [], RelateOptions::fromAssoc([]));
        } catch (RuntimeException) {
            $threw3 = true;
        }
        $this->assertTrue($threw3);
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertNull(
            $contact3->get(Contact::ATTR_ACCOUNT_ID),
            'QA [08:36] HIGH-1: Account\\Contacts::afterRelate() rollback must be idempotent under LIFO rollback.'
        );

        // 4. Contact\Accounts::afterRelate(): same LIFO S0-wins invariant.
        $contact4 = new Contact(Contact::ENTITY_TYPE, $contactDefs, $em, $this->createMock(OrmHelper::class));
        $contact4->set([
            Attribute::ID => 'c-lifo-4',
            Contact::ATTR_ACCOUNT_ID => null,
            'accountName' => null,
        ]);
        $contact4->setAsFetched();

        $relateAccMock = $this->createMock(RDBRelation::class);
        $relateAccMock->method('findOne')->willReturn(null);
        $relateAccMock->method('relate')->willReturnCallback(
            static function () use ($contact4, &$rollbackCbs): void {
                $contact4->set(Contact::ATTR_ACCOUNT_ID, 'acc-1');
                $dirtyS1 = $contact4->captureSaveState();
                $rollbackCbs[] = static function () use ($contact4, $dirtyS1): void {
                    $contact4->restoreSaveState($dirtyS1);
                };

                throw new RuntimeException('Simulated DB error inside relate()');
            }
        );

        $emRelateFail = $this->createMock(EntityManager::class);
        $emRelateFail->method('getTransactionManager')->willReturn($tx);
        $emRelateFail->method('getRelation')->with($contact4, Contact::FIELD_ACCOUNT)->willReturn($relateAccMock);

        $threw4 = false;
        try {
            (new ContactAccountsHook($emRelateFail))->afterRelate($contact4, Contact::FIELD_ACCOUNTS, $acc1, [], RelateOptions::fromAssoc([]));
        } catch (RuntimeException) {
            $threw4 = true;
        }
        $this->assertTrue($threw4);
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertNull(
            $contact4->get(Contact::ATTR_ACCOUNT_ID),
            'QA [08:36] HIGH-1: Contact\\Accounts::afterRelate() rollback must be idempotent under LIFO rollback.'
        );
    }

    public function testBaseEntityAndRdbRelationsHandleHasOneSetNullNoJoinAndCustomForeignIdSet(): void
    {
        $entityDefsArray = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'portalUserId' => ['type' => Entity::FOREIGN, 'relation' => 'portalUser', 'foreign' => Attribute::ID],
                // noJoin: true HAS_ONE generated by LinkConverters\HasOne as VARCHAR + notStorable:
                'badgeId' => ['type' => Entity::VARCHAR, 'notStorable' => true, 'relation' => 'badge', 'foreign' => Attribute::ID],
                'badgeName' => ['type' => Entity::VARCHAR, 'notStorable' => true, 'relation' => 'badge', 'foreign' => 'name'],
                // Custom-named HAS_ONE foreign ID attribute:
                'profileRef' => ['type' => Entity::FOREIGN, 'relation' => 'profile', 'foreign' => Attribute::ID],
                'profileId' => ['type' => Entity::VARCHAR],
                'profileName' => ['type' => Entity::FOREIGN, 'relation' => 'profile', 'foreign' => 'name'],
            ],
            'relations' => [
                'portalUser' => ['type' => Entity::HAS_ONE, 'entity' => User::ENTITY_TYPE, 'foreign' => 'contact'],
                'badge' => ['type' => Entity::HAS_ONE, 'entity' => Account::ENTITY_TYPE, 'foreign' => 'contact', 'noJoin' => true],
                'profile' => ['type' => Entity::HAS_ONE, 'entity' => Account::ENTITY_TYPE, 'foreign' => 'contact'],
            ],
        ];

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(Contact::ENTITY_TYPE)->willReturn(EntityDefs::fromRaw($entityDefsArray, Contact::ENTITY_TYPE));

        $em = $this->createMock(EntityManager::class);
        $ormHelper = $this->createMock(OrmHelper::class);

        $portalUserEntity = new User(User::ENTITY_TYPE, ['attributes' => [Attribute::ID => ['type' => Entity::ID]]], $em, $ormHelper);
        $portalUserEntity->set(Attribute::ID, 'portal-u-1');

        $badgeEntity = new Account(Account::ENTITY_TYPE, ['attributes' => [Attribute::ID => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]]], $em);
        $badgeEntity->set([Attribute::ID => 'badge-1', 'name' => 'Gold']);

        $profileEntity = new Account(Account::ENTITY_TYPE, ['attributes' => [Attribute::ID => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]]], $em);
        $profileEntity->set([Attribute::ID => 'profile-1', 'name' => 'Main Profile']);

        $selectRelatedCalls = [];
        $mapper = $this->createMock(RDBMapper::class);
        $mapper->method('selectRelated')->willReturnCallback(
            static function (Entity $e, string $rel) use (&$selectRelatedCalls, $portalUserEntity, $badgeEntity, $profileEntity): ?Entity {
                $selectRelatedCalls[] = $rel;

                return match ($rel) {
                    'portalUser' => $portalUserEntity,
                    'badge' => $badgeEntity,
                    'profile' => $profileEntity,
                    default => null,
                };
            }
        );

        $em->method('getDefs')->willReturn($defs);
        $em->method('getMapper')->willReturn($mapper);

        $relations = new RDBRelations($em);
        $contact = new Contact(Contact::ENTITY_TYPE, $entityDefsArray, $em, $ormHelper, null, $relations);
        $relations->setEntity($contact);
        $contact->set([
            Attribute::ID => 'c-1',
            'portalUserId' => 'portal-u-1',
            'badgeId' => 'badge-1',
            'profileRef' => 'profile-1',
        ]);
        $contact->setAsFetched();

        // 1. Auditor d5244779 #2: Explicit set('portalUserId', null) must prevent silent DB re-hydration on getOne('portalUser').
        $this->assertSame($portalUserEntity, $relations->getOne('portalUser'));
        $selectRelatedCalls = [];
        $contact->set('portalUserId', null);
        $this->assertNull(
            $relations->getOne('portalUser'),
            'Auditor d5244779 #2: Explicit set(portalUserId, null) must prevent RDBRelations::getOne() from silently re-hydrating from DB.'
        );
        $this->assertSame([], $selectRelatedCalls);

        // 2. QA [08:36] MEDIUM-3a: noJoin: true VARCHAR HAS_ONE ('badgeId') clear() must reset cached relation AND block re-hydration.
        $this->assertSame($badgeEntity, $relations->getOne('badge'));
        $selectRelatedCalls = [];
        $contact->clear('badgeId');
        $this->assertNull(
            $relations->getOne('badge'),
            'QA [08:36] MEDIUM-3a: clear() on noJoin:true VARCHAR HAS_ONE ID attribute must reset cached relation and block DB re-hydration.'
        );
        $this->assertSame([], $selectRelatedCalls);

        // 3. QA [08:36] MEDIUM-3b: Custom HAS_ONE foreign ID ('profileRef'): clear('profileRef') -> relations->set('profile', $new) -> resetAll()
        //    must clear clearedMap['profileRef'] so getOne('profile') works again (and clearing unrelated 'profileId' must NOT shadow 'profileRef').
        $contact->clear('profileRef');
        $this->assertNull($relations->getOne('profile'));

        $relations->set('profile', $profileEntity);
        $relations->resetAll();
        $selectRelatedCalls = [];
        $this->assertSame(
            $profileEntity,
            $relations->getOne('profile'),
            'QA [08:36] MEDIUM-3b: RDBRelations::set() must un-clear custom HAS_ONE foreign ID attribute (profileRef) so relation reloads after resetAll().'
        );

        // Clearing unrelated 'profileId' while custom 'profileRef' is explicitly set must NOT block 'profile'.
        $contact->clear('profileId');
        $relations->resetAll();
        $this->assertSame(
            $profileEntity,
            $relations->getOne('profile'),
            'Auditor d5244779 #2: Clearing unrelated profileId must not shadow defined custom HAS_ONE foreign ID attribute profileRef.'
        );
    }

    public function testTeamAndUserClearAclCacheRollbackHandlesHalfLoadedUserDefaultTeamNameAndNonWrittenRestore(): void
    {
        $userDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'userName' => ['type' => Entity::VARCHAR],
                'defaultTeamId' => ['type' => Entity::FOREIGN_ID],
                'defaultTeamName' => ['type' => Entity::FOREIGN],
            ],
        ];

        $team = $this->createMock(Team::class);
        $team->method('getId')->willReturn('team-1');
        $team->method('has')->willReturnCallback(static fn (string $a): bool => $a === Field::NAME);
        $team->method('get')->willReturnCallback(static fn (string $a): mixed => $a === Field::NAME ? 'Team One' : null);

        $dbDefaultTeamId = 'team-1';
        $loader = $this->createMock(Loader::class);
        $loader->method('load')->willReturnCallback(
            static function (Entity $entity) use (&$dbDefaultTeamId): void {
                if (!$entity->hasFetched('defaultTeamId')) {
                    $entity->setFetched('defaultTeamId', $dbDefaultTeamId);
                }
                if (!$entity->has('defaultTeamId')) {
                    $entity->set('defaultTeamId', $dbDefaultTeamId);
                }
                if (!$entity->hasFetched('defaultTeamName')) {
                    $entity->setFetched('defaultTeamName', $dbDefaultTeamId !== null ? 'Team One' : null);
                }
                if (!$entity->has('defaultTeamName')) {
                    $entity->set('defaultTeamName', $dbDefaultTeamId !== null ? 'Team One' : null);
                }
            }
        );

        $sthOne = $this->createMock(PDOStatement::class);
        $sthOne->method('rowCount')->willReturn(1);
        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(
            static function (Update $q) use (&$dbDefaultTeamId, $sthOne): PDOStatement {
                $dbDefaultTeamId = null;

                return $sthOne;
            }
        );

        $rollbackCbs = [];
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('addAfterCommitCallback');
        $tx->method('addAfterRollbackCallback')->willReturnCallback(
            static function (Closure $cb) use (&$rollbackCbs): void {
                $rollbackCbs[] = $cb;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getTransactionManager')->willReturn($tx);

        // 1. Half-loaded User: defaultTeamId is NOT fetched ($hasFetchedDefaultTeam=false), caller stages defaultTeamId=null
        //    BEFORE unrelate(). Lazy-load mid-tx populates fetched['defaultTeamId']=null; rollback MUST restore fetched='team-1'
        //    so isAttributeChanged('defaultTeamId') remains true (no silent lost update!).
        $halfUser = new CoreEntity(User::ENTITY_TYPE, $userDefs, $em, null, null, $loader);
        $halfUser->set(Attribute::ID, 'u-half');
        $halfUser->set('userName', 'bob');
        $halfUser->setAsFetched();
        $halfUser->setAsPartiallyLoaded();
        $halfUser->set('defaultTeamId', null);

        $teamHook = new TeamClearAclCache($this->createMock(AclCacheClearer::class), $this->createMock(DataManager::class));
        $teamHook->setEntityManager($em);
        $teamHook->afterUnrelate($team, 'users', $halfUser, UnrelateOptions::fromAssoc([]));

        // Mid-tx lazy load reads uncommitted NULL into fetchedValuesContainer:
        $this->assertNull($halfUser->get('defaultTeamName'));
        $this->assertNull($halfUser->getFetched('defaultTeamId'));

        $dbDefaultTeamId = 'team-1';
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertNull($halfUser->get('defaultTeamId'), 'Caller-staged defaultTeamId=null must remain intact.');
        $this->assertSame(
            'team-1',
            $halfUser->getFetched('defaultTeamId'),
            'QA [08:36] MEDIUM-2 / Auditor d5244779 #3: Half-loaded User with staged defaultTeamId must still restore fetched defaultTeamId=team-1 on rollback.'
        );
        $this->assertTrue(
            $halfUser->isAttributeChanged('defaultTeamId'),
            'Restoring fetched defaultTeamId=team-1 keeps isAttributeChanged(defaultTeamId) === true (preventing silent lost update).'
        );

        // 2. Unloaded User hydrated mid-tx then rolled back:
        //    - defaultTeamId restored to 'team-1' with isAttributeWritten('defaultTeamId') === false!
        //    - defaultTeamName restored to 'Team One' (not poisoned as null)!
        $dbDefaultTeamId = 'team-1';
        $unloadedUser = new CoreEntity(User::ENTITY_TYPE, $userDefs, $em, null, null, $loader);
        $unloadedUser->set(Attribute::ID, 'u-unloaded');
        $unloadedUser->set('userName', 'carol');
        $unloadedUser->setAsFetched();
        $unloadedUser->setAsPartiallyLoaded();

        $teamHook->afterUnrelate($team, 'users', $unloadedUser, UnrelateOptions::fromAssoc([]));
        // Trigger mid-tx lazy load (reads uncommitted NULL for both defaultTeamId and defaultTeamName):
        $this->assertNull($unloadedUser->get('defaultTeamId'));
        $this->assertNull($unloadedUser->get('defaultTeamName'));

        $dbDefaultTeamId = 'team-1';
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertSame('team-1', $unloadedUser->get('defaultTeamId'));
        $this->assertSame('team-1', $unloadedUser->getFetched('defaultTeamId'));
        $this->assertFalse(
            $unloadedUser->isAttributeWritten('defaultTeamId'),
            'Auditor d5244779 #3: Rollback of lazy-loaded defaultTeamId must not spuriously mark writtenMap[defaultTeamId]=true.'
        );
        $this->assertSame(
            'Team One',
            $unloadedUser->get('defaultTeamName'),
            'QA [08:36] MEDIUM-2 / Auditor d5244779 #3: Rollback must restore defaultTeamName (not leave poisoned null).'
        );
        $this->assertSame('Team One', $unloadedUser->getFetched('defaultTeamName'));
        $this->assertFalse($unloadedUser->isAttributeWritten('defaultTeamName'));

        // 3. When Team does NOT have 'name' loaded, rollback must unload poisoned defaultTeamName (not leave loaded null).
        $dbDefaultTeamId = 'team-1';
        $stubTeam = $this->createMock(Team::class);
        $stubTeam->method('getId')->willReturn('team-1');
        $stubTeam->method('has')->willReturn(false);

        $unloadedUser2 = new CoreEntity(User::ENTITY_TYPE, $userDefs, $em, null, null, $loader);
        $unloadedUser2->set(Attribute::ID, 'u-unloaded-2');
        $unloadedUser2->set('userName', 'dave');
        $unloadedUser2->setAsFetched();
        $unloadedUser2->setAsPartiallyLoaded();

        $teamHook->afterUnrelate($stubTeam, 'users', $unloadedUser2, UnrelateOptions::fromAssoc([]));
        $this->assertNull($unloadedUser2->get('defaultTeamId'));
        $this->assertTrue($unloadedUser2->hasLoadedAttribute('defaultTeamName'));

        $dbDefaultTeamId = 'team-1';
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }

        $this->assertFalse(
            $unloadedUser2->hasLoadedAttribute('defaultTeamName'),
            'QA [08:36] MEDIUM-2: When Team.name is unavailable, rollback must clear poisoned defaultTeamName instead of keeping loaded null.'
        );

        // 4. Mirror check for User\ClearAclCache::afterUnrelate() (half-loaded User with staged defaultTeamId + Team name).
        $dbDefaultTeamId = 'team-1';
        $rollbackCbs = [];
        $userHook = new UserClearAclCache($this->createMock(AclCacheClearer::class), $this->createMock(DataManager::class));
        $userHook->setEntityManager($em);

        $userEntity = new User(User::ENTITY_TYPE, $userDefs, $em, $this->createMock(OrmHelper::class));
        $userEntity->set([
            Attribute::ID => 'u-direct-1',
            'userName' => 'erin',
            'defaultTeamId' => 'team-1',
            'defaultTeamName' => 'Team One',
        ]);
        $userEntity->setAsFetched();

        $userHook->afterUnrelate($userEntity, 'teams', $team, UnrelateOptions::fromAssoc([]));
        $this->assertNull($userEntity->get('defaultTeamId'));
        $this->assertNull($userEntity->get('defaultTeamName'));

        $dbDefaultTeamId = 'team-1';
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertSame('team-1', $userEntity->get('defaultTeamId'));
        $this->assertSame('Team One', $userEntity->get('defaultTeamName'));
        $this->assertFalse(
            $userEntity->isAttributeWritten('defaultTeamId'),
            'User\\ClearAclCache rollback must restore non-written defaultTeamId without spuriously marking writtenMap.'
        );
        $this->assertFalse(
            $userEntity->isAttributeWritten('defaultTeamName'),
            'User\\ClearAclCache rollback must restore non-written defaultTeamName without spuriously marking writtenMap.'
        );
    }

    public function testPipelineAndPipelineStageDeletedRestorerSyncsDeletedFalseOnNormalRestoreAndNullLiveOrder(): void
    {
        $pipelineDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Pipeline::FIELD_ORDER => ['type' => Entity::INT],
                Attribute::DELETED => ['type' => Entity::BOOL],
            ],
        ];
        $stageDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'pipelineId' => ['type' => Entity::FOREIGN_ID],
                PipelineStage::FIELD_ORDER => ['type' => Entity::INT],
                Attribute::DELETED => ['type' => Entity::BOOL],
            ],
        ];

        $rollbackCbs = [];
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('addAfterCommitCallback');
        $tx->method('addAfterRollbackCallback')->willReturnCallback(
            static function (Closure $cb) use (&$rollbackCbs): void {
                $rollbackCbs[] = $cb;
            }
        );
        $tx->method('run')->willReturnCallback(static fn (Closure $fn) => $fn());

        // 1. Pipeline\DeletedRestorer normal (!$alreadyActive, !$needsReorder) restore MUST sync deleted=false!
        $liveRow = new Pipeline(Pipeline::ENTITY_TYPE, $pipelineDefs);
        $liveRow->set([Attribute::ID => 'p-norm', Pipeline::FIELD_ORDER => 0, Attribute::DELETED => true]);

        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('find')->willReturn(new EntityCollection([$liveRow]));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($sb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($repo);

        $callerPipeline = new Pipeline(Pipeline::ENTITY_TYPE, $pipelineDefs);
        $callerPipeline->set([Attribute::ID => 'p-norm', Pipeline::FIELD_ORDER => 0, Attribute::DELETED => true]);
        $callerPipeline->setAsFetched();

        $restorer = new PipelineDeletedRestorer(
            $this->createMock(DefaultRestorer::class),
            $this->createMock(PipelineCacheClearer::class),
            $this->createMock(PipelineMoveService::class)
        );
        $restorer->setEntityManager($em);
        $restorer->restore($callerPipeline);

        $this->assertFalse(
            (bool) $callerPipeline->get(Attribute::DELETED),
            'QA [08:36] MEDIUM-1: Pipeline\\DeletedRestorer normal restore must sync deleted=false on caller entity.'
        );
        $this->assertFalse((bool) $callerPipeline->getFetched(Attribute::DELETED));

        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];
        $this->assertTrue((bool) $callerPipeline->get(Attribute::DELETED));

        // 2. Pipeline\DeletedRestorer $alreadyActive with liveOrder=null must sync order=null (not keep stale 3).
        $liveNullOrderRow = new Pipeline(Pipeline::ENTITY_TYPE, $pipelineDefs);
        $liveNullOrderRow->set([Attribute::ID => 'p-null', Pipeline::FIELD_ORDER => null, Attribute::DELETED => false]);

        $sbNull = $this->createMock(RDBSelectBuilder::class);
        $sbNull->method('find')->willReturn(new EntityCollection([$liveNullOrderRow]));
        $repoNull = $this->createMock(RDBRepository::class);
        $repoNull->method('clone')->willReturn($sbNull);
        $emNull = $this->createMock(EntityManager::class);
        $emNull->method('getTransactionManager')->willReturn($tx);
        $emNull->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($repoNull);

        $staleNullPipe = new Pipeline(Pipeline::ENTITY_TYPE, $pipelineDefs);
        $staleNullPipe->set([Attribute::ID => 'p-null', Pipeline::FIELD_ORDER => 3, Attribute::DELETED => true]);
        $staleNullPipe->setAsFetched();

        $restorerNull = new PipelineDeletedRestorer(
            $this->createMock(DefaultRestorer::class),
            $this->createMock(PipelineCacheClearer::class),
            $this->createMock(PipelineMoveService::class)
        );
        $restorerNull->setEntityManager($emNull);
        $restorerNull->restore($staleNullPipe);

        $this->assertFalse((bool) $staleNullPipe->get(Attribute::DELETED));
        $this->assertNull(
            $staleNullPipe->get(Pipeline::FIELD_ORDER),
            'QA [08:36] MEDIUM-1: $alreadyActive branch must sync null liveOrder onto caller entity.'
        );

        // 3. PipelineStage\DeletedRestorer normal restore MUST also sync deleted=false!
        $parentPipe = new Pipeline(Pipeline::ENTITY_TYPE, $pipelineDefs);
        $parentPipe->set(Attribute::ID, 'p-1');
        $pipeSb = $this->createMock(RDBSelectBuilder::class);
        $pipeSb->method('select')->willReturnSelf();
        $pipeSb->method('where')->willReturnSelf();
        $pipeSb->method('forUpdate')->willReturnSelf();
        $pipeSb->method('findOne')->willReturn($parentPipe);
        $pipeRepo = $this->createMock(RDBRepository::class);
        $pipeRepo->method('select')->willReturn($pipeSb);

        $liveStage = new PipelineStage(PipelineStage::ENTITY_TYPE, $stageDefs);
        $liveStage->set([Attribute::ID => 's-norm', 'pipelineId' => 'p-1', PipelineStage::FIELD_ORDER => 0, Attribute::DELETED => true]);
        $stageSb = $this->createMock(RDBSelectBuilder::class);
        $stageSb->method('find')->willReturn(new EntityCollection([$liveStage]));
        $stageRepo = $this->createMock(RDBRepository::class);
        $stageRepo->method('clone')->willReturn($stageSb);

        $emStage = $this->createMock(EntityManager::class);
        $emStage->method('getTransactionManager')->willReturn($tx);
        $emStage->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Pipeline::class ? $pipeRepo : $stageRepo
        );

        $callerStage = new PipelineStage(PipelineStage::ENTITY_TYPE, $stageDefs);
        $callerStage->set([Attribute::ID => 's-norm', 'pipelineId' => 'p-1', PipelineStage::FIELD_ORDER => 0, Attribute::DELETED => true]);
        $callerStage->setAsFetched();

        $stageRestorer = new PipelineStageDeletedRestorer(
            $this->createMock(DefaultRestorer::class),
            $this->createMock(PipelineCacheClearer::class),
            $this->createMock(PipelineMoveService::class)
        );
        $stageRestorer->setEntityManager($emStage);
        $stageRestorer->restore($callerStage);

        $this->assertFalse(
            (bool) $callerStage->get(Attribute::DELETED),
            'QA [08:36] MEDIUM-1: PipelineStage\\DeletedRestorer normal restore must sync deleted=false on caller entity.'
        );
        $this->assertFalse((bool) $callerStage->getFetched(Attribute::DELETED));
    }

    public function testAttachmentServiceFindSnapshotAndSeenIdDeduplicationPreventsCrossBatchDrift(): void
    {
        $attDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::FOREIGN_TYPE],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::FOREIGN_TYPE],
                'field' => ['type' => Entity::VARCHAR],
                'role' => ['type' => Entity::VARCHAR],
                'createdById' => ['type' => Entity::FOREIGN_ID],
            ],
        ];

        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        // Build 202 attachments: Batch 1 returns att-001..att-200 (full 200-row batch);
        // simulate concurrent insert pushing att-200 into Batch 2 ([att-200, att-201, att-202])!
        $batch1 = [];
        for ($i = 1; $i <= 200; $i++) {
            $att = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
            $att->set([Attribute::ID => sprintf('att-%03d', $i), 'name' => "file-$i.pdf"]);
            $batch1[] = $att;
        }
        $dup200 = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $dup200->set([Attribute::ID => 'att-200', 'name' => 'file-200.pdf']);
        $att201 = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $att201->set([Attribute::ID => 'att-201', 'name' => 'file-201.pdf']);
        $att202 = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $att202->set([Attribute::ID => 'att-202', 'name' => 'file-202.pdf']);
        $batch2 = [$dup200, $att201, $att202];

        $batchCalls = 0;
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturnCallback(
            function (Select $q) use (&$batchCalls, $batch1, $batch2): RDBSelectBuilder {
                $batchCalls++;
                $rows = $batchCalls === 1 ? $batch1 : $batch2;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('find')->willReturn(new EntityCollection($rows, Attachment::ENTITY_TYPE));

                return $sb;
            }
        );

        $txRunCalls = 0;
        $beforeStartInvoked = false;
        $executedSql = [];

        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $pdo->method('exec')->willReturnCallback(
            static function (string $sql) use (&$executedSql): int {
                $executedSql[] = $sql;

                return 0;
            }
        );

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('getLevel')->willReturn(0);
        $tx->method('run')->willReturnCallback(
            static function (Closure $fn, ?Closure $beforeStart = null) use (&$txRunCalls, &$beforeStartInvoked): mixed {
                $txRunCalls++;

                if ($beforeStart !== null) {
                    $beforeStartInvoked = true;
                    $beforeStart();
                }

                return $fn();
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with(Attachment::ENTITY_TYPE)->willReturn($repo);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getPDO')->willReturn($pdo);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('checkEntityRead')->willReturn(true);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('withSearchParams')->willReturnSelf();
        $coreSelectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from(Attachment::ENTITY_TYPE));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $filterProvider = $this->createMock(FilterProvider::class);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static fn (string $cls): object => match ($cls) {
                SelectBuilderFactory::class => $selectBuilderFactory,
                ListLoadProcessor::class => $listLoadProcessor,
                FilterProvider::class => $filterProvider,
                default => throw new RuntimeException("Unexpected createWithBinding($cls)"),
            }
        );
        $injectableFactory->method('create')->willReturnCallback(
            static fn (string $cls): object => match ($cls) {
                ApplierClassNameListProvider::class => $applierProvider,
                default => throw new RuntimeException("Unexpected create($cls)"),
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array|string $path, mixed $d = null): mixed => $d);

        $refAttSvc = new ReflectionClass(AttachmentRecordService::class);
        /** @var AttachmentRecordService $service */
        $service = $refAttSvc->newInstanceWithoutConstructor();
        $refAttSvc->getProperty('entityType')->setValue($service, Attachment::ENTITY_TYPE);
        $service->setEntityManager($em);
        $service->setUser($regularAdmin);
        $service->setAcl($acl);
        $service->setMetadata($metadata);
        $service->setInjectableFactory($injectableFactory);
        $service->setConfig($this->createMock(Config::class));

        $result = $service->find(SearchParams::create()->withOffset(198)->withMaxSize(5));
        $returnedIds = [];

        foreach ($result->getCollection() as $item) {
            $returnedIds[] = $item->getId();
        }

        $this->assertSame(
            ['att-199', 'att-200', 'att-201', 'att-202'],
            $returnedIds,
            'Auditor 3d3a7f3d #1: Cross-batch shifted boundary row att-200 must NOT be duplicated in Attachment::find() page.'
        );
        $this->assertSame(
            202,
            $result->getTotal(),
            'Auditor 3d3a7f3d #1: Cross-batch shifted boundary row att-200 must NOT inflate Attachment::find() total.'
        );
        $this->assertSame(
            1,
            $txRunCalls,
            'Auditor 3d3a7f3d #1: Out-of-tx Attachment::find() scan must run inside a single snapshot transaction.'
        );
        $this->assertTrue($beforeStartInvoked);
        $this->assertContains(
            'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ',
            $executedSql,
            'Auditor 3d3a7f3d #1: MySQL/MariaDB snapshot transaction must request REPEATABLE READ isolation.'
        );
    }
}
