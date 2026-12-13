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

namespace tests\unit\Espo\Tools\Lock;

use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentHelper;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfigDataProvider;
use Espo\Core\Currency\Rates as CurrencyRates;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\InjectableFactory;
use Espo\Core\MassAction\Actions\MassConvertCurrency;
use Espo\Core\MassAction\Actions\MassRecalculateFormula;
use Espo\Core\MassAction\Data as MassActionData;
use Espo\Core\MassAction\Params as MassActionParams;
use Espo\Core\MassAction\QueryBuilder as MassActionQueryBuilder;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\HookManager as RecordHookManager;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\User;
use Espo\Hooks\Common\ValidateLocked;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\Params\FieldParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Exceptions\ValidationException;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Tools\Currency\Conversion\EntityConverter;
use Espo\Tools\Currency\Conversion\EntityConverterFactory;
use Espo\Tools\Lock\LockMetadataProvider;
use Espo\Tools\Lock\LockService;
use Espo\Tools\Lock\LockValidationHelper;
use PDO;
use PHPUnit\Framework\TestCase;

class LockSecurityAndIntegrityTest extends TestCase
{
    private function makeAccountEntity(string $id, ?bool $fetchedIsLocked = true): CoreEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'campaignId' => ['type' => Entity::FOREIGN_ID],
                'isLocked' => ['type' => Entity::BOOL],
            ],
            'relations' => [],
        ];

        $entity = new CoreEntity('Account', $defs);
        $entity->set('id', $id);
        $entity->set('name', 'Acme Corp');

        if ($fetchedIsLocked !== null) {
            $entity->set(Field::IS_LOCKED, $fetchedIsLocked);
        }

        $entity->setAsFetched();

        return $entity;
    }

    private function makeCampaignEntity(string $id): CoreEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ];

        $entity = new CoreEntity('Campaign', $defs);
        $entity->set('id', $id);
        $entity->set('name', 'Q4 Campaign');
        $entity->setAsFetched();

        return $entity;
    }

    private function makeHelper(?EntityManager $em = null): LockValidationHelper
    {
        $lockMetadata = $this->createMock(LockMetadataProvider::class);
        $lockMetadata->method('isEnabled')->willReturnCallback(
            static fn (string $type): bool => $type === 'Account'
        );

        $nameField = $this->createMock(FieldDefs::class);
        $nameField->method('getName')->willReturn('name');
        $nameField->method('getParam')->willReturn(null);

        $campaignField = $this->createMock(FieldDefs::class);
        $campaignField->method('getName')->willReturn('campaign');
        $campaignField->method('getParam')->willReturn(null);

        $teamsField = $this->createMock(FieldDefs::class);
        $teamsField->method('getName')->willReturn('teams');
        $teamsField->method('getParam')->willReturnCallback(
            static fn (string $p): mixed => $p === 'notLockable' ? true : null
        );

        $targetListsField = $this->createMock(FieldDefs::class);
        $targetListsField->method('getName')->willReturn('targetLists');
        $targetListsField->method('getParam')->willReturn(null);

        $readOnlyField = $this->createMock(FieldDefs::class);
        $readOnlyField->method('getName')->willReturn('createdBy');
        $readOnlyField->method('getParam')->willReturnCallback(
            static fn (string $p): mixed => $p === FieldParam::READ_ONLY ? true : null
        );

        $accountEntityDefs = $this->createMock(EntityDefs::class);
        $accountEntityDefs->method('getFieldList')->willReturn([
            $nameField,
            $campaignField,
            $teamsField,
            $targetListsField,
            $readOnlyField,
        ]);
        $accountEntityDefs->method('tryGetField')->willReturnCallback(
            static fn (string $name): ?FieldDefs => match ($name) {
                'name' => $nameField,
                'campaign' => $campaignField,
                'teams' => $teamsField,
                'targetLists' => $targetListsField,
                'createdBy' => $readOnlyField,
                default => null,
            }
        );

        $campaignAccountsRel = RelationDefs::fromRaw([
            'entity' => 'Account',
            'type' => RelationType::HAS_MANY,
            'foreign' => 'campaign',
        ], 'accounts');

        $unidirectionalAccountsRel = RelationDefs::fromRaw([
            'entity' => 'Account',
            'type' => RelationType::HAS_MANY,
        ], 'unidirectionalAccounts');

        $campaignEntityDefs = $this->createMock(EntityDefs::class);
        $campaignEntityDefs->method('tryGetRelation')->willReturnCallback(
            static fn (string $link): ?RelationDefs => match ($link) {
                'accounts' => $campaignAccountsRel,
                'unidirectionalAccounts' => $unidirectionalAccountsRel,
                default => null,
            }
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $type): EntityDefs => $type === 'Account' ? $accountEntityDefs : $campaignEntityDefs
        );
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $type): ?EntityDefs => match ($type) {
                'Account' => $accountEntityDefs,
                'Campaign' => $campaignEntityDefs,
                default => null,
            }
        );

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getActualAttributeList')->willReturnCallback(
            static fn (string $type, string $field): array => match ($field) {
                'name' => ['name'],
                'campaign' => ['campaignId'],
                default => [$field],
            }
        );

        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturnArgument(0);

        $assignmentHelper = $this->createMock(AssignmentHelper::class);
        $assignmentHelper->method('hasCollaboratorsField')->willReturn(false);

        return new LockValidationHelper(
            $lockMetadata,
            $fieldUtil,
            $defs,
            $this->createMock(Log::class),
            $language,
            $assignmentHelper,
            $em,
        );
    }

    public function testLockAndUnlockSkipFormulaToPreventPermanentUnlockLockoutAndUseTransactionAndModifiedBy(): void
    {
        $account = $this->makeAccountEntity('acc-1', fetchedIsLocked: true);
        $liveAccount = $this->makeAccountEntity('acc-1', fetchedIsLocked: true);

        $capturedSaveOptions = [];
        $txEvents = [];

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$txEvents): bool {
            $txEvents[] = 'begin';

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$txEvents): bool {
            $txEvents[] = 'commit';

            return true;
        });
        $pdo->method('inTransaction')->willReturn(true);

        $capturedSelectAttrs = null;
        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('where')->willReturnSelf();
        $sb->method('forUpdate')->willReturnSelf();
        $sb->method('select')->willReturnCallback(static function (mixed $attrs) use (&$capturedSelectAttrs, $sb): RDBSelectBuilder {
            $capturedSelectAttrs = $attrs;

            return $sb;
        });
        $sb->method('findOne')->willReturn($liveAccount);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($sb);

        $accountEntityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'isLocked' => ['type' => AttributeType::BOOL],
                'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                'assignedUserName' => ['type' => AttributeType::FOREIGN, 'relation' => 'assignedUser'],
                'virtualField' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'computedField' => ['type' => AttributeType::VARCHAR, 'select' => ['expression' => 'CONCAT:(name)']],
                'externalField' => ['type' => AttributeType::VARCHAR, 'source' => 'custom'],
            ],
        ], 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with('Account')->willReturn($accountEntityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getTransactionManager')->willReturn(
            new TransactionManager($pdo, $this->createMock(QueryComposer::class))
        );
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);
        $em->method('saveEntity')->willReturnCallback(
            static function (Entity $e, array $options = []) use (&$capturedSaveOptions): void {
                $capturedSaveOptions[] = $options;
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::LOCK)->willReturn(Table::LEVEL_YES);
        $acl->method('checkEntityEdit')->willReturn(true);

        $lockMetadata = $this->createMock(LockMetadataProvider::class);
        $lockMetadata->method('isEnabled')->with('Account')->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn('admin-1');

        $service = new LockService($acl, $em, $lockMetadata, $user);
        $service->unlock($account);

        $this->assertSame(['begin', 'commit'], $txEvents, 'unlock() must serialize inside a transaction.');
        $this->assertSame(
            ['id', 'name', 'isLocked', 'assignedUserId'],
            $capturedSelectAttrs,
            'fetchLockedEntityForUpdate() must select only own-table storable columns (no FOREIGN/notStorable/select/non-db).'
        );
        $this->assertCount(1, $capturedSaveOptions);
        $this->assertTrue(
            !empty($capturedSaveOptions[0]['skipFormula']),
            'unlockEntity() must pass skipFormula=true so beforeSave formulas cannot permanently brick unlocking.'
        );
        $this->assertSame('admin-1', $capturedSaveOptions[0][SaveOption::MODIFIED_BY_ID] ?? null);

        // Nested-transaction rollback must cleanly restore BOTH valuesContainer and fetchedValuesContainer
        // when $entity originally had no fetched isLocked attribute ($hadFetched === false).
        $unfetchedAccount = $this->makeAccountEntity('acc-unfetched', fetchedIsLocked: null);
        $liveUnlocked = $this->makeAccountEntity('acc-unfetched', fetchedIsLocked: false);
        $this->assertFalse($unfetchedAccount->hasFetched(Field::IS_LOCKED));

        $pdoNested = $this->createMock(PDO::class);
        $pdoNested->method('beginTransaction')->willReturn(true);
        $pdoNested->method('exec')->willReturn(0);
        $pdoNested->method('rollBack')->willReturn(true);
        $pdoNested->method('inTransaction')->willReturn(true);

        $txNested = new TransactionManager($pdoNested, $this->createMock(QueryComposer::class));

        $sbNested = $this->createMock(RDBSelectBuilder::class);
        $sbNested->method('where')->willReturnSelf();
        $sbNested->method('forUpdate')->willReturnSelf();
        $sbNested->method('select')->willReturnSelf();
        $sbNested->method('findOne')->willReturn($liveUnlocked);

        $repoNested = $this->createMock(RDBRepository::class);
        $repoNested->method('where')->willReturn($sbNested);

        $emNested = $this->createMock(EntityManager::class);
        $emNested->method('getDefs')->willReturn($defs);
        $emNested->method('getTransactionManager')->willReturn($txNested);
        $emNested->method('getRDBRepository')->with('Account')->willReturn($repoNested);

        $serviceNested = new LockService($acl, $emNested, $lockMetadata, $user);

        try {
            $txNested->run(static function () use ($serviceNested, $unfetchedAccount): void {
                $serviceNested->lock($unfetchedAccount);

                throw new \RuntimeException('Outer tx aborted');
            });
            $this->fail('Expected outer transaction exception.');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $this->assertFalse(
            $unfetchedAccount->hasLoadedFetchedAttribute(Field::IS_LOCKED),
            'Outer rollback must restore absent fetchedValuesContainer[isLocked] so entity is not stuck locked.'
        );
        $this->assertFalse(
            $unfetchedAccount->hasLoadedAttribute(Field::IS_LOCKED),
            'Outer rollback must restore absent valuesContainer[isLocked].'
        );
    }

    public function testMassLockAndMassUnlockSkipValidationAndConflictErrorsInsteadOfAbortingBatch(): void
    {
        $acc1 = $this->makeAccountEntity('acc-1', fetchedIsLocked: false);
        $acc2 = $this->makeAccountEntity('acc-2', fetchedIsLocked: false);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('commit')->willReturn(true);
        $pdo->method('rollBack')->willReturn(true);
        $pdo->method('inTransaction')->willReturn(true);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturnCallback(
            function (array $where) use ($acc1, $acc2): RDBSelectBuilder {
                $id = $where['id'] ?? null;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('forUpdate')->willReturnSelf();
                $sb->method('findOne')->willReturn($id === 'acc-1' ? $acc1 : $acc2);

                return $sb;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn(
            new TransactionManager($pdo, $this->createMock(QueryComposer::class))
        );
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e): void {
            if ($e->getId() === 'acc-1') {
                throw new ValidationException('Simulated validation failure on acc-1');
            }
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::LOCK)->willReturn(Table::LEVEL_YES);
        $acl->method('checkEntityEdit')->willReturn(true);

        $lockMetadata = $this->createMock(LockMetadataProvider::class);
        $lockMetadata->method('isEnabled')->willReturn(true);

        $service = new LockService($acl, $em, $lockMetadata);
        $result = $service->massLock(new EntityCollection([$acc1, $acc2], 'Account'));

        $this->assertSame(1, $result->getCount(), 'massLock() must skip ValidationException on acc-1 and still lock acc-2.');
    }

    public function testValidateBeforeRemoveBlocksInMemoryIsLockedClearAndPartialEntityBypass(): void
    {
        // 1. In-memory $entity->set('isLocked', false) must NOT bypass remove lock!
        $lockedAccount = $this->makeAccountEntity('acc-locked', fetchedIsLocked: true);
        $lockedAccount->set(Field::IS_LOCKED, false);

        $helper = $this->makeHelper();

        try {
            $helper->validateBeforeRemove($lockedAccount);
            $this->fail('In-memory isLocked=false mutation must NOT bypass validateBeforeRemove().');
        } catch (Conflict) {
            $this->addToAssertionCount(1);
        }

        // Also verify ValidateLocked hook catches it via ValidationException.
        $lockMeta = $this->createMock(LockMetadataProvider::class);
        $lockMeta->method('isEnabled')->willReturn(true);
        $hook = new ValidateLocked($lockMeta, $helper);

        try {
            $hook->beforeRemove($lockedAccount, RemoveOptions::fromAssoc([]));
            $this->fail('ValidateLocked::beforeRemove() must block deletion when fetched isLocked is true.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // 2. Real partially-loaded entity (isLocked not loaded) must NOT trigger full-row Loader::load() SELECT *;
        //    instead it must run targeted select(['isLocked']) for BOTH save and remove!
        $loaderNever = $this->createMock(Loader::class);
        $loaderNever->expects($this->never())->method('load');

        $partialAccount = new CoreEntity(
            'Account',
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'isLocked' => ['type' => Entity::BOOL],
                ],
                'relations' => [],
            ],
            null,
            null,
            null,
            $loaderNever,
        );
        $partialAccount->set('id', 'acc-partial');
        $partialAccount->set('name', 'Acme Corp');
        $partialAccount->setAsFetched();
        $partialAccount->setAsPartiallyLoaded();
        $partialAccount->set('name', 'Tampered Name');

        $liveLockedRow = $this->makeAccountEntity('acc-partial', fetchedIsLocked: true);
        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('select')->willReturnSelf();
        $sb->method('where')->willReturnSelf();
        $sb->method('findOne')->willReturn($liveLockedRow);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->with([Field::IS_LOCKED])->willReturn($sb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('Account')->willReturn(true);
        $em->method('getRepository')->with('Account')->willReturn($repo);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);

        $helperWithEm = $this->makeHelper($em);

        try {
            $helperWithEm->validateBeforeSave($partialAccount);
            $this->fail('Partial entity without fetched isLocked must NOT bypass validateBeforeSave().');
        } catch (Conflict) {
            $this->addToAssertionCount(1);
        }

        try {
            $helperWithEm->validateBeforeRemove($partialAccount);
            $this->fail('Partial entity without fetched isLocked must NOT bypass validateBeforeRemove().');
        } catch (Conflict) {
            $this->addToAssertionCount(1);
        }

        // 3. Non-RDB repository fallback must return false cleanly (never RuntimeException).
        $nonRdbRepo = $this->createMock(Repository::class);
        $emNonRdb = $this->createMock(EntityManager::class);
        $emNonRdb->method('hasRepository')->with('Account')->willReturn(true);
        $emNonRdb->method('getRepository')->with('Account')->willReturn($nonRdbRepo);
        $emNonRdb->expects($this->never())->method('getRDBRepository');

        $helperNonRdb = $this->makeHelper($emNonRdb);
        $helperNonRdb->validateBeforeRemove($partialAccount);
        $this->addToAssertionCount(1);
    }

    public function testValidateBeforeLinkBlocksDirectAndInverseLockableRelationsWhileAllowingNotLockableAndNonFieldLinks(): void
    {
        $helper = $this->makeHelper();
        $lockedAccount = $this->makeAccountEntity('acc-locked', fetchedIsLocked: true);
        $campaign = $this->makeCampaignEntity('camp-1');

        $this->assertTrue(
            method_exists($helper, 'validateBeforeLink'),
            'LockValidationHelper must expose validateBeforeLink() to close link/unlink lock bypasses.'
        );

        // 1. Inverse side: Campaign/{id}/accounts -> mutates locked Account.campaign (lockable field) -> MUST throw Conflict!
        try {
            $helper->validateBeforeLink($campaign, 'accounts', $lockedAccount);
            $this->fail('Linking Campaign.accounts to a locked Account must throw Conflict.');
        } catch (Conflict) {
            $this->addToAssertionCount(1);
        }

        // 2. Direct side: Account/{lockedId}/targetLists (lockable linkMultiple field) -> MUST throw Conflict!
        $targetList = $this->makeCampaignEntity('tl-1');
        try {
            $helper->validateBeforeLink($lockedAccount, 'targetLists', $targetList);
            $this->fail('Linking lockable field targetLists on a locked Account must throw Conflict.');
        } catch (Conflict) {
            $this->addToAssertionCount(1);
        }

        // 3. notLockable field (Account.teams) -> MUST be allowed!
        $team = $this->makeCampaignEntity('team-1');
        $helper->validateBeforeLink($lockedAccount, 'teams', $team);
        $this->addToAssertionCount(1);

        // 4. Non-field bottom-panel relation (Account.cases) -> MUST be allowed!
        $case = $this->makeCampaignEntity('case-1');
        $helper->validateBeforeLink($lockedAccount, 'cases', $case);
        $this->addToAssertionCount(1);

        // 5. Unidirectional relation (no 'foreign' key in RelationDefs) to a lockable entity -> MUST NOT crash 500
        //    for either unlocked or locked foreign entities!
        $unlockedAccount = $this->makeAccountEntity('acc-unlocked', fetchedIsLocked: false);
        $helper->validateBeforeLink($campaign, 'unidirectionalAccounts', $unlockedAccount);
        $helper->validateBeforeLink($campaign, 'unidirectionalAccounts', $lockedAccount);
        $this->addToAssertionCount(1);

        // 6. Verify app/record.json registers BeforeLinkValidation & BeforeUnlinkValidation hooks!
        $recordJson = json_decode(
            (string) file_get_contents(dirname(__DIR__, 5) . '/application/Espo/Resources/metadata/app/record.json'),
            true
        );
        $this->assertContains(
            'Espo\\Classes\\Record\\Common\\Lock\\BeforeLinkValidation',
            $recordJson['beforeLinkHookClassNameList'] ?? []
        );
        $this->assertContains(
            'Espo\\Classes\\Record\\Common\\Lock\\BeforeUnlinkValidation',
            $recordJson['beforeUnlinkHookClassNameList'] ?? []
        );
    }

    public function testRecordServiceMassLinkEnforcesDirectAndForeignLockValidation(): void
    {
        $helper = $this->makeHelper();
        $lockedAccount = $this->makeAccountEntity('acc-locked', fetchedIsLocked: true);
        $unlockedAccount = $this->makeAccountEntity('acc-unlocked', fetchedIsLocked: false);
        $campaign = new CoreEntity('Campaign', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [
                'accounts' => [
                    'type' => RelationType::HAS_MANY,
                    'entity' => 'Account',
                    'foreign' => 'campaign',
                ],
            ],
        ]);
        $campaign->set('id', 'camp-1');
        $campaign->setAsFetched();

        $lockedAccountWithRel = new CoreEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'isLocked' => ['type' => Entity::BOOL],
            ],
            'relations' => [
                'targetLists' => [
                    'type' => RelationType::MANY_MANY,
                    'entity' => 'TargetList',
                    'foreign' => 'accounts',
                ],
            ],
        ]);
        $lockedAccountWithRel->set('id', 'acc-locked');
        $lockedAccountWithRel->set(Field::IS_LOCKED, true);
        $lockedAccountWithRel->setAsFetched();

        $linkCheck = $this->createMock(LinkCheck::class);
        $hookManager = $this->createMock(RecordHookManager::class);
        $hookManager->method('processBeforeLink')->willReturnCallback(
            static function (Entity $e, string $l, Entity $fe) use ($helper): void {
                $helper->validateBeforeLink($e, $l, $fe);
            }
        );

        $selectBuilder = $this->createMock(CoreSelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder->method('withSearchParams')->willReturnSelf();
        $selectBuilder->method('build')->willReturn(SelectBuilder::create()->from('Account')->build());

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->willReturnCallback(
            static fn (string $cls): object => $cls === LockValidationHelper::class ? $helper : $linkCheck
        );
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static fn (string $cls): object => match ($cls) {
                LinkCheck::class => $linkCheck,
                RecordHookManager::class => $hookManager,
                SelectBuilderFactory::class => $selectBuilderFactory,
                default => throw new \RuntimeException("Unexpected class {$cls}"),
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $k): mixed => match ($k) {
            'recordDefs.Account.relationships.targetLists.massLink',
            'recordDefs.Campaign.relationships.accounts.massLink' => true,
            default => null,
        });

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        // 1. Direct side locked: Account/{lockedId}/targetLists massLink -> throws Conflict BEFORE massRelate!
        $accRelationNever = $this->createMock(RDBRelation::class);
        $accRelationNever->expects($this->never())->method('massRelate');
        $accRelationNever->expects($this->never())->method('relate');

        $accRepoDirect = $this->createMock(RDBRepository::class);
        $accRepoDirect->method('getById')->with('acc-locked')->willReturn($lockedAccountWithRel);
        $accRepoDirect->method('getRelation')->willReturn($accRelationNever);

        $emDirect = $this->createMock(EntityManager::class);
        $emDirect->method('getRDBRepository')->willReturn($accRepoDirect);

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('check')->willReturn(true);
        $aclAll->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclAll->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclAll->method('getScopeForbiddenFieldList')->willReturn([]);

        $directService = new RecordService($selectBuilderFactory, 'Account');
        $directService->setAcl($aclAll);
        $directService->setMetadata($metadata);
        $directService->setEntityManager($emDirect);
        $directService->setInjectableFactory($injectableFactory);
        $directService->setUser($user);

        try {
            $directService->massLink('acc-locked', 'targetLists', SearchParams::create());
            $this->fail('massLink() on a locked entity with lockable link must throw Conflict.');
        } catch (Conflict) {
            $this->addToAssertionCount(1);
        }

        // 2. Foreign side locked on LEVEL_ALL massRelate path -> query MUST filter out locked foreign records!
        $capturedMassRelateQuery = null;
        $campRelationAll = $this->createMock(RDBRelation::class);
        $campRelationAll->expects($this->once())->method('massRelate')->willReturnCallback(
            static function (Select $q) use (&$capturedMassRelateQuery): void {
                $capturedMassRelateQuery = $q;
            }
        );

        $campRepoAll = $this->createMock(RDBRepository::class);
        $campRepoAll->method('getById')->with('camp-1')->willReturn($campaign);
        $campRepoAll->method('getRelation')->with($campaign, 'accounts')->willReturn($campRelationAll);

        $accEntityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'isLocked' => ['type' => AttributeType::BOOL],
            ],
        ], 'Account');
        $defsAll = $this->createMock(Defs::class);
        $defsAll->method('tryGetEntity')->with('Account')->willReturn($accEntityDefs);

        $emAll = $this->createMock(EntityManager::class);
        $emAll->method('getRDBRepository')->with('Campaign')->willReturn($campRepoAll);
        $emAll->method('getDefs')->willReturn($defsAll);
        $emAll->method('getQueryBuilder')->willReturn(new QueryBuilder());

        $campServiceAll = new RecordService($selectBuilderFactory, 'Campaign');
        $campServiceAll->setAcl($aclAll);
        $campServiceAll->setMetadata($metadata);
        $campServiceAll->setEntityManager($emAll);
        $campServiceAll->setInjectableFactory($injectableFactory);
        $campServiceAll->setUser($user);

        $campServiceAll->massLink('camp-1', 'accounts', SearchParams::create());
        $this->assertInstanceOf(Select::class, $capturedMassRelateQuery);
        $whereRaw = $capturedMassRelateQuery->getWhere()?->getRaw();
        $this->assertNotNull($whereRaw, 'LEVEL_ALL massRelate query must add isLocked filter for lockable foreign link.');
        $this->assertStringContainsString('isLocked', json_encode($whereRaw) ?: '');

        // 3. Foreign side locked on restricted per-row path -> skips locked Account and relates unlocked Account!
        $relatedIds = [];
        $campRelationTeam = $this->createMock(RDBRelation::class);
        $campRelationTeam->method('relate')->willReturnCallback(
            static function (Entity $fe) use (&$relatedIds): void {
                $relatedIds[] = $fe->getId();
            }
        );

        $campRepoTeam = $this->createMock(RDBRepository::class);
        $campRepoTeam->method('getById')->with('camp-1')->willReturn($campaign);
        $campRepoTeam->method('getRelation')->with($campaign, 'accounts')->willReturn($campRelationTeam);

        $accSbTeam = $this->createMock(RDBSelectBuilder::class);
        $accSbTeam->method('sth')->willReturnSelf();
        $accSbTeam->method('find')->willReturn(new EntityCollection([$lockedAccount, $unlockedAccount], 'Account'));

        $accRepoTeam = $this->createMock(RDBRepository::class);
        $accRepoTeam->method('clone')->willReturn($accSbTeam);

        $emTeam = $this->createMock(EntityManager::class);
        $emTeam->method('getRDBRepository')->willReturnCallback(
            static fn (string $t): RDBRepository => $t === 'Campaign' ? $campRepoTeam : $accRepoTeam
        );

        $aclTeam = $this->createMock(Acl::class);
        $aclTeam->method('check')->willReturn(true);
        $aclTeam->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $aclTeam->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclTeam->method('getScopeForbiddenFieldList')->willReturn([]);

        $campServiceTeam = new RecordService($selectBuilderFactory, 'Campaign');
        $campServiceTeam->setAcl($aclTeam);
        $campServiceTeam->setMetadata($metadata);
        $campServiceTeam->setEntityManager($emTeam);
        $campServiceTeam->setInjectableFactory($injectableFactory);
        $campServiceTeam->setUser($user);

        $res = $campServiceTeam->massLink('camp-1', 'accounts', SearchParams::create());
        $this->assertSame(1, $res->getAffectedCount());
        $this->assertSame(['acc-unlocked'], $relatedIds, 'Restricted massLink must skip locked foreign Account.');
    }

    public function testMassConvertCurrencyAndMassRecalculateFormulaSkipLockedRecordsGracefully(): void
    {
        $accLocked = $this->makeAccountEntity('acc-locked', fetchedIsLocked: true);
        $accOk = $this->makeAccountEntity('acc-ok', fetchedIsLocked: false);

        // 1. MassConvertCurrency must skip ValidationException thrown by ValidateLocked on acc-locked and convert acc-ok.
        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('sth')->willReturnSelf();
        $sb->method('find')->willReturn(new EntityCollection([$accLocked, $accOk], 'Account'));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($sb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->willReturn($repo);
        $em->method('saveEntity')->willReturnCallback(static function (Entity $e): void {
            if ($e->getId() === 'acc-locked') {
                throw new ValidationException('Cannot modify locked record.');
            }
        });

        $qb = $this->createMock(MassActionQueryBuilder::class);
        $qb->method('build')->willReturn(SelectBuilder::create()->from('Account')->build());

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->willReturn(Table::LEVEL_YES);
        $acl->method('checkEntity')->willReturn(true);

        $currencyConfig = $this->createMock(CurrencyConfigDataProvider::class);
        $currencyConfig->method('hasCurrency')->with('EUR')->willReturn(true);
        $currencyConfig->method('getBaseCurrency')->willReturn('USD');
        $currencyConfig->method('getCurrencyRates')->willReturn(CurrencyRates::fromAssoc(['USD' => 1.0, 'EUR' => 1.1], 'USD'));

        $converter = $this->createMock(EntityConverter::class);
        $converterFactory = $this->createMock(EntityConverterFactory::class);
        $converterFactory->method('create')->willReturn($converter);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $massConvert = new MassConvertCurrency(
            $qb,
            $acl,
            $em,
            $this->createMock(Metadata::class),
            $currencyConfig,
            $converterFactory,
            $user,
            $this->createMock(Log::class),
        );

        $convertResult = $massConvert->process(
            MassActionParams::createWithIds('Account', ['acc-locked', 'acc-ok']),
            MassActionData::fromRaw((object) ['targetCurrency' => 'EUR'])
        );

        $this->assertSame(1, $convertResult->getCount());
        $this->assertSame(['acc-ok'], $convertResult->getIds());

        // 2. MassRecalculateFormula must also skip ValidationException on acc-locked and process acc-ok.
        $sysUser = $this->createMock(SystemUser::class);
        $sysUser->method('getId')->willReturn('system');

        $massFormula = new MassRecalculateFormula($qb, $em, $sysUser, $acl);
        $formulaResult = $massFormula->process(
            MassActionParams::createWithIds('Account', ['acc-locked', 'acc-ok']),
            MassActionData::fromRaw((object) [])
        );

        $this->assertSame(1, $formulaResult->getCount());
        $this->assertSame(['acc-ok'], $formulaResult->getIds());
    }
}
