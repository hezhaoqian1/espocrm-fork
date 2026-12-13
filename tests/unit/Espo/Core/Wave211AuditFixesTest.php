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
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\DataManager;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportError;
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
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use Espo\Tools\Pipeline\CacheClearer as PipelineCacheClearer;
use Espo\Tools\Pipeline\MoveService as PipelineMoveService;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Wave #211 TDD regressions closing remaining QA [05:25] M3/M4, QA [05:40] M3/M4,
 * and Deep Strict Quality Auditor 25885419 (#1/#4/#5/#6) ORM/Import/rollback findings:
 * 1. Hooks/{Team,User}/ClearAclCache: read loaded attribute state BEFORE executing conditional UPDATE
 *    so partially-loaded User does not lazy-load post-UPDATE NULL and lose rollback restoration.
 * 2. Modules/Crm/Hooks/{Account/Contacts,Contact/Accounts}: preserve hasFetched=false and deep-clone
 *    nested stdClass (accountsColumns) on rollback; sync/clear Contact.accountName on Contact\Accounts::afterRelate().
 * 3. Classes/Record/Pipeline{,Stage}/DeletedRestorer: sync order/deleted on $alreadyActive and !$needsReorder
 *    with rollback restoration preserving hasFetched.
 * 4. Tools/Import/Import: trim whitespace-only IDs ('   ') across CREATE, CREATE_AND_UPDATE, and UPDATE.
 * 5. Tools/Import/Import: truncateVarcharString() drops only bisected UTF-8 %XX sequences without stripping
 *    intact legacy non-UTF-8 %E9 escapes earlier in the URL; guard $parsed !== null before json_encode().
 * 6. Tools/Import/Import: processForeignNames() and processForeignFields() catch ValidationError per attribute
 *    so all foreign validation failures on a row are collected instead of short-circuiting.
 * 7. ORM/BaseEntity & RDBRelations: resetRelationForAttribute() supports custom BELONGS_TO key;
 *    clearing a HAS_ONE foreign ID prevents RDBRelations::getOne() from silently re-hydrating from DB
 *    (including across clone), while allowing re-load after explicit set().
 */
class Wave211AuditFixesTest extends TestCase
{
    public function testTeamAndUserClearAclCacheReadsLoadedStateBeforeUpdateOnPartiallyLoadedUser(): void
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

        // Track live DB value inside the transaction: 'team-1' before UPDATE, null after UPDATE.
        $dbDefaultTeamId = 'team-1';
        $loaderCalls = 0;

        $loader = $this->createMock(Loader::class);
        $loader->method('load')->willReturnCallback(
            static function (Entity $entity) use (&$dbDefaultTeamId, &$loaderCalls): void {
                $loaderCalls++;
                $entity->set('defaultTeamId', $dbDefaultTeamId);
                $entity->set('defaultTeamName', $dbDefaultTeamId !== null ? 'Team One' : null);
                $entity->setFetched('defaultTeamId', $dbDefaultTeamId);
                $entity->setFetched('defaultTeamName', $dbDefaultTeamId !== null ? 'Team One' : null);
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

        // 1. Team\ClearAclCache::afterUnrelate() on partially-loaded User entity (CoreEntity with real Loader):
        //    must NOT trigger Loader::load() after UPDATE (reading post-UPDATE NULL), AND if hydrated mid-tx
        //    before outer rollback, rollback must restore defaultTeamId='team-1'.
        $partialUser1 = new CoreEntity(User::ENTITY_TYPE, $userDefs, $em, null, null, $loader);
        $partialUser1->set(Attribute::ID, 'u-partial-1');
        $partialUser1->set('userName', 'alice');
        $partialUser1->setAsFetched();
        $partialUser1->setAsPartiallyLoaded();

        $teamHook = new TeamClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class)
        );
        $teamHook->setEntityManager($em);
        $teamHook->afterUnrelate($team, 'users', $partialUser1, UnrelateOptions::fromAssoc([]));

        $this->assertSame(
            0,
            $loaderCalls,
            'QA [05:40] M3: Team\\ClearAclCache must read loaded state via hasLoadedAttribute() BEFORE UPDATE without triggering partial lazy-load.'
        );
        $this->assertTrue($partialUser1->isPartiallyLoaded(), 'Partially-loaded User must remain partially loaded when defaultTeamId was not loaded.');

        // Simulate mid-tx hydration reading uncommitted NULL, then outer tx rollback:
        $this->assertNull($partialUser1->get('defaultTeamId'));
        $this->assertSame(1, $loaderCalls);

        $dbDefaultTeamId = 'team-1';
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertSame(
            'team-1',
            $partialUser1->get('defaultTeamId'),
            'QA [05:40] M3: Outer tx rollback after mid-tx hydration must restore defaultTeamId to pre-UPDATE team-1.'
        );
        $this->assertSame('team-1', $partialUser1->getFetched('defaultTeamId'));

        // 2. User\ClearAclCache::afterUnrelate() on partially-loaded User where defaultTeamId IS loaded
        //    but defaultTeamName is NOT loaded: must NOT trigger loadPartiallyLoaded() on unloaded defaultTeamName,
        //    must keep isPartiallyLoaded()===true, clear defaultTeamId, and restore it on rollback.
        $dbDefaultTeamId = 'team-1';

        $partialUser2 = new User(User::ENTITY_TYPE, $userDefs, $em, $this->createMock(OrmHelper::class));
        $partialUser2->set(Attribute::ID, 'u-partial-2');
        $partialUser2->set('defaultTeamId', 'team-1');
        $partialUser2->setAsFetched();
        $partialUser2->setAsPartiallyLoaded();

        $userHook = new UserClearAclCache(
            $this->createMock(AclCacheClearer::class),
            $this->createMock(DataManager::class)
        );
        $userHook->setEntityManager($em);
        $userHook->afterUnrelate($partialUser2, 'teams', $team, UnrelateOptions::fromAssoc([]));

        $this->assertTrue(
            $partialUser2->isPartiallyLoaded(),
            'QA [05:40] M3: User\\ClearAclCache must not trigger loadPartiallyLoaded() on unloaded defaultTeamName.'
        );
        $this->assertNull($partialUser2->get('defaultTeamId'));
        $this->assertNull($partialUser2->getFetched('defaultTeamId'));

        $dbDefaultTeamId = 'team-1';
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }

        $this->assertSame('team-1', $partialUser2->get('defaultTeamId'));
        $this->assertSame('team-1', $partialUser2->getFetched('defaultTeamId'));
        $this->assertTrue($partialUser2->isPartiallyLoaded());
    }

    public function testContactAndAccountHooksRollbackPreservesUnfetchedAndDeepClonesColumnsAndSyncsAfterRelate(): void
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

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRelation')->willReturn($relMock);

        $acc1 = $this->createMock(Account::class);
        $acc1->method('getId')->willReturn('acc-1');

        // 1. Account\Contacts::afterUnrelate(): attribute staged to null with hasFetched=false MUST retain
        //    hasFetched=false & isAttributeChanged=true after rollback, AND nested stdClass inside
        //    accountsColumns must be deep-cloned so later inner mutation does not corrupt rollback snapshot!
        $innerCol2 = (object) ['role' => 'Advisor'];
        $contact1 = new Contact(Contact::ENTITY_TYPE, $contactDefs, $em, $this->createMock(OrmHelper::class));
        $contact1->set(Attribute::ID, 'c-unf-1');
        $contact1->set(Contact::ATTR_ACCOUNT_ID, 'acc-1');
        $contact1->set('accountsIds', ['acc-1', 'acc-2']);
        $contact1->set('accountsColumns', (object) [
            'acc-1' => (object) ['role' => 'CEO'],
            'acc-2' => $innerCol2,
        ]);
        $contact1->setAsFetched();
        // Stage accountName=null WITHOUT it ever being in fetchedValuesContainer:
        $contact1->set('accountName', null);
        $this->assertFalse($contact1->hasFetched('accountName'));
        $this->assertTrue($contact1->isAttributeChanged('accountName'));

        (new AccountContactsHook($em))->afterUnrelate($acc1, 'contacts', $contact1, UnrelateOptions::fromAssoc([]));

        // Simulate in-place mutation of nested stdClass before rollback:
        $innerCol2->role = 'CORRUPTED_BEFORE_ROLLBACK';

        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertFalse(
            $contact1->hasFetched('accountName'),
            'QA [05:40] M4: Rollback must preserve hasFetched(accountName) === false when accountName was never fetched.'
        );
        $this->assertTrue(
            $contact1->isAttributeChanged('accountName'),
            'QA [05:40] M4: Rollback must preserve isAttributeChanged(accountName) === true for staged null unfetched attribute.'
        );
        $restoredCols = $contact1->get('accountsColumns');
        $this->assertSame(
            'Advisor',
            $restoredCols->{'acc-2'}->role ?? null,
            'QA [05:40] M4: Rollback snapshot must deep-clone nested stdClass inside accountsColumns.'
        );

        // 2. Contact\Accounts::afterUnrelate(): identical unfetched-null & deep-clone guarantee.
        $innerCol2b = (object) ['role' => 'Board'];
        $contact2 = new Contact(Contact::ENTITY_TYPE, $contactDefs, $em, $this->createMock(OrmHelper::class));
        $contact2->set(Attribute::ID, 'c-unf-2');
        $contact2->set(Contact::ATTR_ACCOUNT_ID, 'acc-1');
        $contact2->set('accountsIds', ['acc-1', 'acc-2']);
        $contact2->set('accountsColumns', (object) [
            'acc-1' => (object) ['role' => 'CEO'],
            'acc-2' => $innerCol2b,
        ]);
        $contact2->setAsFetched();
        $contact2->set('accountName', null);
        $this->assertFalse($contact2->hasFetched('accountName'));

        (new ContactAccountsHook($em))->afterUnrelate($contact2, Contact::FIELD_ACCOUNTS, $acc1, UnrelateOptions::fromAssoc([]));
        $innerCol2b->role = 'MUTATED';

        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertFalse($contact2->hasFetched('accountName'));
        $this->assertTrue($contact2->isAttributeChanged('accountName'));
        $this->assertSame('Board', $contact2->get('accountsColumns')->{'acc-2'}->role ?? null);

        // 3. Contact\Accounts::afterRelate(): replacing soft-deleted primary MUST sync/clear accountName
        //    (and rollback both accountId & accountName if tx rolls back).
        $accountRel = $this->createMock(RDBRelation::class);
        $accountRel->method('findOne')->willReturn(null);
        $accountRel->method('relate')->willReturnCallback(
            static function (Entity $foreign) use (&$activeContactForRelate): void {
                // BaseMapper::addRelation only sets accountId + fetched accountId, NOT accountName!
                $activeContactForRelate->set(Contact::ATTR_ACCOUNT_ID, $foreign->getId());
                $activeContactForRelate->setFetched(Contact::ATTR_ACCOUNT_ID, $foreign->getId());
            }
        );

        $emRelate = $this->createMock(EntityManager::class);
        $emRelate->method('getTransactionManager')->willReturn($tx);
        $emRelate->method('getEntityById')->willReturn(null);
        $emRelate->method('getRelation')->with($this->anything(), Contact::FIELD_ACCOUNT)->willReturn($accountRel);

        $contact3 = new Contact(Contact::ENTITY_TYPE, $contactDefs, $emRelate, $this->createMock(OrmHelper::class));
        $contact3->set(Attribute::ID, 'c-rel-3');
        $contact3->set(Contact::ATTR_ACCOUNT_ID, 'deleted-acc');
        $contact3->set('accountName', 'Deleted Co');
        $contact3->setAsFetched();
        $activeContactForRelate = $contact3;

        $newAcc = $this->createMock(Account::class);
        $newAcc->method('getId')->willReturn('new-acc');
        $newAcc->method('has')->with(Field::NAME)->willReturn(true);
        $newAcc->method('get')->with(Field::NAME)->willReturn('New Active Co');

        (new ContactAccountsHook($emRelate))->afterRelate($contact3, Contact::FIELD_ACCOUNTS, $newAcc, [], RelateOptions::fromAssoc([]));

        $this->assertSame('new-acc', $contact3->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame(
            'New Active Co',
            $contact3->get('accountName'),
            'QA [05:40] M4: Contact\\Accounts::afterRelate() must sync Contact.accountName instead of leaving stale soft-deleted accountName.'
        );
        $this->assertSame('New Active Co', $contact3->getFetched('accountName'));

        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertSame('deleted-acc', $contact3->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertSame('Deleted Co', $contact3->get('accountName'));

        // Stub Account (has('name') === false) must clear stale 'Deleted Co' to null.
        $stubAcc = $this->createMock(Account::class);
        $stubAcc->method('getId')->willReturn('stub-acc');
        $stubAcc->method('has')->with(Field::NAME)->willReturn(false);

        (new ContactAccountsHook($emRelate))->afterRelate($contact3, Contact::FIELD_ACCOUNTS, $stubAcc, [], RelateOptions::fromAssoc([]));

        $this->assertSame('stub-acc', $contact3->get(Contact::ATTR_ACCOUNT_ID));
        $this->assertNull(
            $contact3->get('accountName'),
            'QA [05:40] M4: Contact\\Accounts::afterRelate() with stub Account must clear stale accountName to null.'
        );
    }

    public function testPipelineAndPipelineStageDeletedRestorerSyncsOrderAndDeletedOnAlreadyActiveAndNoReorder(): void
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

        // 1. Pipeline\DeletedRestorer when $alreadyActive === true: must sync deleted=false & order=liveOrder (2)
        //    and register rollback restoration preserving hasFetched(order)=false.
        $liveActiveRow = new Pipeline(Pipeline::ENTITY_TYPE, $pipelineDefs);
        $liveActiveRow->set([Attribute::ID => 'p-1', Pipeline::FIELD_ORDER => 2, Attribute::DELETED => false]);

        $sbActive = $this->createMock(RDBSelectBuilder::class);
        $sbActive->method('find')->willReturn(new EntityCollection([$liveActiveRow]));

        $repoActive = $this->createMock(RDBRepository::class);
        $repoActive->method('clone')->willReturn($sbActive);

        $emActive = $this->createMock(EntityManager::class);
        $emActive->method('getTransactionManager')->willReturn($tx);
        $emActive->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($repoActive);

        $stalePipeline = new Pipeline(Pipeline::ENTITY_TYPE, $pipelineDefs);
        $stalePipeline->set(Attribute::ID, 'p-1');
        $stalePipeline->set(Attribute::DELETED, true);
        $stalePipeline->setAsFetched();
        // order was NOT fetched:
        $this->assertFalse($stalePipeline->hasFetched(Pipeline::FIELD_ORDER));

        $restorer = new PipelineDeletedRestorer(
            $this->createMock(DefaultRestorer::class),
            $this->createMock(PipelineCacheClearer::class),
            $this->createMock(PipelineMoveService::class)
        );
        $restorer->setEntityManager($emActive);
        $restorer->restore($stalePipeline);

        $this->assertFalse(
            (bool) $stalePipeline->get(Attribute::DELETED),
            'Auditor 25885419 #6: Pipeline\\DeletedRestorer on $alreadyActive must sync deleted=false on caller entity.'
        );
        $this->assertSame(
            2,
            $stalePipeline->get(Pipeline::FIELD_ORDER),
            'Auditor 25885419 #6: Pipeline\\DeletedRestorer on $alreadyActive must sync live order on caller entity.'
        );

        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $rollbackCbs = [];

        $this->assertTrue((bool) $stalePipeline->get(Attribute::DELETED));
        $this->assertFalse($stalePipeline->hasFetched(Pipeline::FIELD_ORDER), 'Rollback must preserve hasFetched(order) === false.');

        // 2. PipelineStage\DeletedRestorer when !$needsReorder but live DB order (1) differs from stale entity order (0):
        $liveSibling = new PipelineStage(PipelineStage::ENTITY_TYPE, $stageDefs);
        $liveSibling->set([Attribute::ID => 's-0', 'pipelineId' => 'p-1', PipelineStage::FIELD_ORDER => 0, Attribute::DELETED => false]);
        $liveTarget = new PipelineStage(PipelineStage::ENTITY_TYPE, $stageDefs);
        $liveTarget->set([Attribute::ID => 's-1', 'pipelineId' => 'p-1', PipelineStage::FIELD_ORDER => 1, Attribute::DELETED => true]);

        $parentPipe = new Pipeline(Pipeline::ENTITY_TYPE, $pipelineDefs);
        $parentPipe->set(Attribute::ID, 'p-1');

        $pipeSb = $this->createMock(RDBSelectBuilder::class);
        $pipeSb->method('select')->willReturnSelf();
        $pipeSb->method('where')->willReturnSelf();
        $pipeSb->method('forUpdate')->willReturnSelf();
        $pipeSb->method('findOne')->willReturn($parentPipe);

        $pipeRepo = $this->createMock(RDBRepository::class);
        $pipeRepo->method('select')->willReturn($pipeSb);

        $stageSb = $this->createMock(RDBSelectBuilder::class);
        $stageSb->method('find')->willReturn(new EntityCollection([$liveSibling, $liveTarget]));

        $stageRepo = $this->createMock(RDBRepository::class);
        $stageRepo->method('clone')->willReturn($stageSb);

        $emStage = $this->createMock(EntityManager::class);
        $emStage->method('getTransactionManager')->willReturn($tx);
        $emStage->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Pipeline::class ? $pipeRepo : $stageRepo
        );

        $staleStage = new PipelineStage(PipelineStage::ENTITY_TYPE, $stageDefs);
        $staleStage->set([Attribute::ID => 's-1', 'pipelineId' => 'p-1', PipelineStage::FIELD_ORDER => 0, Attribute::DELETED => true]);
        $staleStage->setAsFetched();

        $stageRestorer = new PipelineStageDeletedRestorer(
            $this->createMock(DefaultRestorer::class),
            $this->createMock(PipelineCacheClearer::class),
            $this->createMock(PipelineMoveService::class)
        );
        $stageRestorer->setEntityManager($emStage);
        $stageRestorer->restore($staleStage);

        $this->assertSame(
            1,
            $staleStage->get(PipelineStage::FIELD_ORDER),
            'Auditor 25885419 #6: PipelineStage\\DeletedRestorer on !$needsReorder must sync live DB order onto caller entity.'
        );
        $this->assertSame(1, $staleStage->getFetched(PipelineStage::FIELD_ORDER));

        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }
        $this->assertSame(0, $staleStage->get(PipelineStage::FIELD_ORDER));
        $this->assertSame(0, $staleStage->getFetched(PipelineStage::FIELD_ORDER));
    }

    public function testImportTrimsWhitespaceIdAcrossCreateUpdateAndCreateAndUpdate(): void
    {
        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
            ],
        ], Account::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(Account::ENTITY_TYPE)->willReturn($accountDefs);

        $findOneCalls = 0;
        $savedEntities = [];
        $createdErrors = [];

        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('where')->willReturnSelf();
        $sb->method('findOne')->willReturnCallback(static function () use (&$findOneCalls): ?Entity {
            $findOneCalls++;

            return null;
        });

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($sb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with(Account::ENTITY_TYPE)->willReturn($repo);
        $em->method('getNewEntity')->with(Account::ENTITY_TYPE)->willReturnCallback(
            fn (): CoreEntity => new CoreEntity(Account::ENTITY_TYPE, [
                'attributes' => [
                    Attribute::ID => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                ],
            ], $em)
        );
        $em->method('saveEntity')->willReturnCallback(
            static function (Entity $e) use (&$savedEntities): void {
                $savedEntities[] = $e->hasId() ? $e->getId() : null;
                if (!$e->hasId()) {
                    $e->set(Attribute::ID, 'generated-' . count($savedEntities));
                }
            }
        );
        $em->method('createEntity')->willReturnCallback(
            function (string $type, array $values) use (&$createdErrors, $em): CoreEntity {
                $e = new CoreEntity($type, [
                    'attributes' => [
                        Attribute::ID => ['type' => Entity::ID],
                        'type' => ['type' => Entity::VARCHAR],
                    ],
                ], $em);
                $e->set($values);
                if ($type === ImportError::ENTITY_TYPE) {
                    $createdErrors[] = $e;
                }

                return $e;
            }
        );

        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-ws-id');
        $errorIndex = 0;

        // 1. ACTION_CREATE with whitespace-only id '   ': must NOT set id='   ' on entity!
        $importCreate = $this->createImportInstance($em, Account::ENTITY_TYPE);
        $importCreate->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_CREATE)
                ->withSkipDuplicateChecking()
        );
        $resCreate = $importRow->invokeArgs($importCreate, [['id', 'name'], ['   ', 'Alpha'], 0, $importEntity, &$errorIndex]);
        $this->assertTrue($resCreate['isImported'] ?? false);
        $this->assertCount(1, $savedEntities);
        $this->assertNull(
            $savedEntities[0],
            'QA [05:25] M3: ACTION_CREATE must not persist whitespace-only primary key "   ".'
        );

        // 2. ACTION_CREATE_AND_UPDATE with updateBy=['id'] and id='   ': must skip lookup AND not persist id='   '!
        $importUpsert = $this->createImportInstance($em, Account::ENTITY_TYPE);
        $importUpsert->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_CREATE_AND_UPDATE)
                ->withUpdateBy([0])
                ->withSkipDuplicateChecking()
        );
        $resUpsert = $importRow->invokeArgs($importUpsert, [['id', 'name'], ['   ', 'Beta'], 1, $importEntity, &$errorIndex]);
        $this->assertTrue($resUpsert['isImported'] ?? false);
        $this->assertSame(
            0,
            $findOneCalls,
            'QA [05:25] M3: ACTION_CREATE_AND_UPDATE with whitespace-only id must skip DB lookup.'
        );
        $this->assertCount(2, $savedEntities);
        $this->assertNull(
            $savedEntities[1],
            'QA [05:25] M3: ACTION_CREATE_AND_UPDATE must not persist whitespace-only primary key "   ".'
        );

        // 3. ACTION_UPDATE with updateBy=['id'] and id='' or '   ': must NOT query WHERE id=''/'   ' and must record NOT_FOUND.
        $importUpdate = $this->createImportInstance($em, Account::ENTITY_TYPE);
        $importUpdate->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_UPDATE)
                ->withUpdateBy([0])
        );
        $resUpd1 = $importRow->invokeArgs($importUpdate, [['id', 'name'], ['', 'Gamma'], 2, $importEntity, &$errorIndex]);
        $resUpd2 = $importRow->invokeArgs($importUpdate, [['id', 'name'], ['   ', 'Delta'], 3, $importEntity, &$errorIndex]);
        $this->assertTrue($resUpd1['isError'] ?? false);
        $this->assertTrue($resUpd2['isError'] ?? false);
        $this->assertSame(
            0,
            $findOneCalls,
            'QA [05:25] M3: ACTION_UPDATE with blank or whitespace-only id must not execute WHERE id="" / "   ".'
        );
        $this->assertCount(2, $createdErrors);
        $this->assertSame(ImportError::TYPE_NOT_FOUND, $createdErrors[0]->get('type'));
        $this->assertSame(ImportError::TYPE_NOT_FOUND, $createdErrors[1]->get('type'));
    }

    public function testImportTruncateVarcharPreservesLegacyPercentEscapesAndDropsOnlyBisectedUtf8(): void
    {
        $em = $this->createMock(EntityManager::class);
        $import = $this->createImportInstance($em, Account::ENTITY_TYPE);
        $truncate = new ReflectionMethod(Import::class, 'truncateVarcharString');

        // 1. Legacy Latin-1 %E9 earlier in URL followed by valid %20 escapes: truncating at %20 boundary MUST preserve %E9%20!
        $legacyUrl = 'https://example.com/%E9%20%20%20';
        $this->assertSame(
            'https://example.com/%E9%20',
            $truncate->invoke($import, $legacyUrl, 26, true),
            'Auditor 25885419 #4: truncateVarcharString() must not strip intact legacy non-UTF-8 %E9 escapes earlier in the URL.'
        );

        // 2. Legacy %E9 immediately before 3-byte UTF-8 '中' (%E4%B8%AD): cutting inside %E4%B8%AD must drop ONLY %E4%B8, preserving %E9!
        $mixedUrl = 'https://example.com/%E9%E4%B8%AD';
        $this->assertSame(
            'https://example.com/%E9',
            $truncate->invoke($import, $mixedUrl, 29, true),
            'Auditor 25885419 #4: Cutting inside %E4%B8%AD after legacy %E9 must drop only bisected %E4%B8 and keep %E9 intact.'
        );

        // 3. 4-byte UTF-8 emoji '😀' (%F0%9F%98%80) bisected at %F0%9F%98 -> cleanly drops all 3 leading bytes of the bisected emoji.
        $emojiUrl = 'https://example.com/ok%F0%9F%98%80';
        $this->assertSame(
            'https://example.com/ok',
            $truncate->invoke($import, $emojiUrl, 31, true)
        );
        // Cutting mid-%XX token (%F0%9F%9) also drops the entire bisected emoji cleanly.
        $this->assertSame(
            'https://example.com/ok',
            $truncate->invoke($import, $emojiUrl, 30, true)
        );
    }

    public function testImportForeignAttributeLoopsCollectAllValidationErrorsWithoutShortCircuiting(): void
    {
        $contactDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'lastName' => ['type' => Entity::VARCHAR],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                'parentAccountId' => ['type' => Entity::FOREIGN_ID],
                'parentAccountName' => ['type' => Entity::FOREIGN, 'relation' => 'parentAccount', 'foreign' => 'name'],
                'accountCode' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'code'],
            ],
            'fields' => [
                'lastName' => ['type' => 'varchar'],
                'account' => ['type' => 'link'],
                'parentAccount' => ['type' => 'link'],
                'accountCode' => ['type' => 'foreign', 'relateOnImport' => true],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => Account::ENTITY_TYPE, 'key' => 'accountId'],
                'parentAccount' => ['type' => Entity::BELONGS_TO, 'entity' => Account::ENTITY_TYPE, 'key' => 'parentAccountId'],
            ],
        ], Contact::ENTITY_TYPE);

        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'code' => ['type' => Entity::VARCHAR],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'code' => ['type' => 'varchar'],
            ],
        ], Account::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $t): EntityDefs => $t === Account::ENTITY_TYPE ? $accountDefs : $contactDefs
        );

        $pdoErr = new PDOException('SQLSTATE[22021]: invalid byte sequence');
        $pdoErr->errorInfo = ['22021', 7, 'invalid byte sequence'];

        $lookupCount = 0;
        $accSb = $this->createMock(RDBSelectBuilder::class);
        $accSb->method('select')->willReturnSelf();
        $accSb->method('where')->willReturnSelf();
        $accSb->method('findOne')->willReturnCallback(static function () use (&$lookupCount, $pdoErr): ?Entity {
            $lookupCount++;

            throw $pdoErr;
        });

        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('clone')->willReturn($accSb);

        $capturedErrorData = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with(Account::ENTITY_TYPE)->willReturn($accRepo);
        $em->method('getNewEntity')->with(Contact::ENTITY_TYPE)->willReturnCallback(
            fn (): CoreEntity => new CoreEntity(Contact::ENTITY_TYPE, [
                'attributes' => [
                    Attribute::ID => ['type' => Entity::ID],
                    'lastName' => ['type' => Entity::VARCHAR],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'accountName' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                    'parentAccountId' => ['type' => Entity::FOREIGN_ID],
                    'parentAccountName' => ['type' => Entity::FOREIGN, 'relation' => 'parentAccount', 'foreign' => 'name'],
                    'accountCode' => ['type' => Entity::FOREIGN, 'relation' => 'account', 'foreign' => 'code'],
                ],
                'relations' => [
                    'account' => ['type' => Entity::BELONGS_TO, 'entity' => Account::ENTITY_TYPE, 'key' => 'accountId'],
                    'parentAccount' => ['type' => Entity::BELONGS_TO, 'entity' => Account::ENTITY_TYPE, 'key' => 'parentAccountId'],
                ],
            ], $em)
        );
        $em->method('createEntity')->willReturnCallback(
            function (string $type, array $values) use (&$capturedErrorData, $em): CoreEntity {
                if ($type === ImportError::ENTITY_TYPE) {
                    $capturedErrorData[] = $values;
                }

                return new CoreEntity($type, ['attributes' => [Attribute::ID => ['type' => Entity::ID]]], $em);
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (array $path, mixed $default = null): mixed {
            if ($path === ['entityDefs', Contact::ENTITY_TYPE, 'fields', 'accountCode', 'relateOnImport']) {
                return true;
            }

            return $default;
        });

        $import = $this->createImportInstance($em, Contact::ENTITY_TYPE, $metadata);
        $import->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_CREATE)
                ->withSkipDuplicateChecking()
        );

        $importEntity = $this->createMock(ImportEntity::class);
        $importEntity->method('getId')->willReturn('imp-multi-foreign');
        $importRow = new ReflectionMethod(Import::class, 'importRow');
        $errorIndex = 0;

        $res = $importRow->invokeArgs(
            $import,
            [
                ['lastName', 'accountName', 'parentAccountName', 'accountCode'],
                ['Smith', 'Bad1', 'Bad2', 'Bad3'],
                0,
                $importEntity,
                &$errorIndex,
            ]
        );

        $this->assertTrue($res['isError'] ?? false);
        $this->assertSame(
            3,
            $lookupCount,
            'Auditor 25885419 #5: All foreign name and relateOnImport attributes must be evaluated instead of aborting after the first ValidationError.'
        );
        $this->assertCount(1, $capturedErrorData);
        $failures = $capturedErrorData[0]['validationFailures'] ?? [];
        $this->assertCount(
            3,
            $failures,
            'Auditor 25885419 #5: All 3 foreign validation failures must be recorded on the ImportError.'
        );
        $this->assertSame(['accountName', 'parentAccountName', 'accountCode'], array_map(static fn (object $f): string => $f->field, $failures));
    }

    public function testBaseEntityClearAndRdbRelationsRespectCustomBelongsToKeyAndClearedHasOne(): void
    {
        $entityDefsArray = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'ownerRef' => ['type' => Entity::FOREIGN_ID],
                'portalUserId' => ['type' => Entity::FOREIGN, 'relation' => 'portalUser', 'foreign' => Attribute::ID],
            ],
            'relations' => [
                'owner' => ['type' => Entity::BELONGS_TO, 'entity' => User::ENTITY_TYPE, 'key' => 'ownerRef'],
                'portalUser' => ['type' => Entity::HAS_ONE, 'entity' => User::ENTITY_TYPE, 'foreign' => 'contact'],
            ],
        ];

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(Contact::ENTITY_TYPE)->willReturn(EntityDefs::fromRaw($entityDefsArray, Contact::ENTITY_TYPE));

        $em = $this->createMock(EntityManager::class);
        $ormHelper = $this->createMock(OrmHelper::class);

        $portalUserEntity = new User(User::ENTITY_TYPE, ['attributes' => [Attribute::ID => ['type' => Entity::ID]]], $em, $ormHelper);
        $portalUserEntity->set(Attribute::ID, 'portal-u-1');

        $ownerEntity = new User(User::ENTITY_TYPE, ['attributes' => [Attribute::ID => ['type' => Entity::ID]]], $em, $ormHelper);
        $ownerEntity->set(Attribute::ID, 'owner-1');

        $selectRelatedCalls = [];
        $mapper = $this->createMock(RDBMapper::class);
        $mapper->method('selectRelated')->willReturnCallback(
            static function (Entity $e, string $rel) use (&$selectRelatedCalls, $portalUserEntity, $ownerEntity): ?Entity {
                $selectRelatedCalls[] = $rel;

                if ($rel === 'portalUser') {
                    return $portalUserEntity;
                }

                if ($rel === 'owner') {
                    return $e->get('ownerRef') !== null ? $ownerEntity : null;
                }

                return null;
            }
        );

        $em->method('getDefs')->willReturn($defs);
        $em->method('getMapper')->willReturn($mapper);

        $relationsMap = new RelationsMap();
        $relations = new RDBRelations($em);
        $contact = new Contact(Contact::ENTITY_TYPE, $entityDefsArray, $em, $ormHelper, null, $relations);
        $relations->setEntity($contact);
        $relations->setRelationsMap($relationsMap);
        $relationsMap->set($contact, $relations);
        $contact->set(Attribute::ID, 'contact-1');
        $contact->set('ownerRef', 'owner-1');
        $contact->set('portalUserId', 'portal-u-1');
        $contact->setAsFetched();

        // 1. Custom BELONGS_TO key ('ownerRef' for relation 'owner'): clearing 'ownerRef' must invalidate cached 'owner'.
        $this->assertSame($ownerEntity, $relations->getOne('owner'));
        $contact->clear('ownerRef');
        $this->assertNull(
            $relations->getOne('owner'),
            'QA [05:25] M4: BaseEntity::clear() on custom BELONGS_TO key must invalidate cached relation.'
        );

        // 2. HAS_ONE ('portalUser'): after clear('portalUserId'), getOne('portalUser') MUST NOT re-hydrate from DB!
        $selectRelatedCalls = [];
        $contact->clear('portalUserId');
        $this->assertNull(
            $relations->getOne('portalUser'),
            'QA [05:25] M4: Cleared HAS_ONE foreign ID must prevent RDBRelations::getOne() from silently re-hydrating forbidden entity from DB.'
        );
        $this->assertSame(
            [],
            $selectRelatedCalls,
            'QA [05:25] M4: Mapper::selectRelated() must not be called for a cleared HAS_ONE relation.'
        );

        // 3. Cloning a Contact with cleared HAS_ONE must ALSO remain cleared (never silently re-hydrate from DB on clone!).
        $cloned = clone $contact;
        $clonedRels = $relationsMap->get($cloned);
        $this->assertInstanceOf(RDBRelations::class, $clonedRels);
        $this->assertNull(
            $clonedRels->getOne('portalUser'),
            'QA [05:25] M4: Cloned entity with cleared HAS_ONE foreign ID must not re-hydrate from DB.'
        );
        $this->assertSame([], $selectRelatedCalls);

        // 4. Positive control: explicitly setting portalUserId again un-clears it so getOne('portalUser') loads normally.
        $contact->set('portalUserId', 'portal-u-1');
        $this->assertSame($portalUserEntity, $relations->getOne('portalUser'));
        $this->assertSame(['portalUser'], $selectRelatedCalls);
    }

    private function createImportInstance(
        EntityManager $em,
        string $entityType = 'Account',
        ?Metadata $metadata = null
    ): Import {
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('check')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $selectBuilder = $this->createMock(CoreSelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn(Select::fromRaw(['from' => $entityType]));
        $selectBuilder->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from($entityType));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $valMgr = $this->createMock(FieldValidationManager::class);
        $valMgr->method('processAll')->willReturn([]);
        $linkCheck = $this->createMock(LinkCheck::class);
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static fn (string $cls): object => $cls === FieldValidationManager::class ? $valMgr : $linkCheck
        );

        $assignmentCheckerManager = $this->createMock(AssignmentCheckerManager::class);
        $assignmentCheckerManager->method('check')->willReturn(true);

        $import = new Import(
            $aclManager,
            $em,
            $metadata ?? $this->createMock(Metadata::class),
            $this->createMock(User::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(RecordServiceContainer::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $valMgr,
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $this->createMock(SystemRestriction::class),
            $assignmentCheckerManager,
            $this->createMock(AssignmentCheckerHelper::class),
            $injectableFactory,
            $selectBuilderFactory,
        );
        $import->setEntityType($entityType);
        $import->setParams(ImportParams::create());

        return $import;
    }
}
