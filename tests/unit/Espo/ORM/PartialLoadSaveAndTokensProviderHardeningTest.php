<?php

namespace tests\unit\Espo\ORM;

use Closure;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Map\DataBuilder;
use Espo\Core\Acl\Table;
use Espo\Core\Acl\FieldData;
use Espo\Core\ApplicationState;
use Espo\Core\Field\DateTime;
use Espo\Core\HookManager;
use Espo\Core\ORM\EntityFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Repositories\Database;
use Espo\Core\Utils\Crypt;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata as AppMetadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Email;
use Espo\Entities\OAuthAccount;
use Espo\Entities\OAuthProvider;
use Espo\ORM\BaseEntity;
use Espo\ORM\CollectionFactory;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\DataLoader\RDBLoader;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory as OrmEntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Mapper\RDBMapper;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Update;
use Espo\ORM\Relation\RDBRelations;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Tools\OAuth\GenericProviderFactory;
use Espo\Tools\OAuth\TokenSetter;
use Espo\Tools\OAuth\TokensProvider;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class PartialLoadSaveAndTokensProviderHardeningTest extends TestCase
{
    public function testRound40F1TokensProviderFetchUsesForUpdateInNestedTxAndForShareAtTopLevel(): void
    {
        $crypt = $this->createMock(Crypt::class);
        $crypt->method('decrypt')->willReturnCallback(static fn (string $s): string => $s);
        $tokenSetter = new TokenSetter($crypt);

        $provider = $this->createMock(OAuthProvider::class);
        $provider->method('isActive')->willReturn(true);

        $freshExp = DateTime::createNow()->modify('+1 hour');
        $makeAcc = function () use ($provider, $freshExp): OAuthAccount {
            $acc = $this->getMockBuilder(OAuthAccount::class)
                ->setConstructorArgs([
                    OAuthAccount::ENTITY_TYPE,
                    [
                        'attributes' => [
                            'id' => ['type' => AttributeType::ID],
                            'accessToken' => ['type' => AttributeType::PASSWORD],
                            'refreshToken' => ['type' => AttributeType::PASSWORD],
                            'expiresAt' => ['type' => AttributeType::DATETIME],
                            'providerId' => ['type' => AttributeType::FOREIGN_ID],
                        ],
                    ],
                ])
                ->onlyMethods(['getProvider', 'getExpiresAt'])
                ->getMock();
            $acc->method('getProvider')->willReturn($provider);
            $acc->method('getExpiresAt')->willReturn($freshExp);
            $acc->set(['id' => 'oa-nested', 'accessToken' => 'tok', 'refreshToken' => 'ref']);
            $acc->setAsFetched();

            return $acc;
        };

        $runCase = function (bool $isStarted) use ($makeAcc, $tokenSetter, $crypt): string {
            $lockMode = 'none';
            $tm = $this->createMock(TransactionManager::class);
            $tm->method('isStarted')->willReturn($isStarted);
            $tm->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

            $makeSb = function (string $mode) use ($makeAcc, &$lockMode): RDBSelectBuilder {
                $lockMode = $mode;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('where')->willReturn($sb);
                $sb->method('select')->willReturn($sb);
                $sb->method('findOne')->willReturn($makeAcc());

                return $sb;
            };
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('forShare')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb('forShare'));
            $repo->method('forUpdate')->willReturnCallback(static fn (): RDBSelectBuilder => $makeSb('forUpdate'));

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($tm);
            $em->method('getRDBRepositoryByClass')->willReturn($repo);
            $em->method('getDefs')->willReturn($this->createMock(Defs::class));

            $tp = new TokensProvider($em, $this->createMock(GenericProviderFactory::class), $tokenSetter, $crypt);
            $tp->get('oa-nested');

            return $lockMode;
        };

        $this->assertSame('forShare', $runCase(false), 'Top-level TokensProvider::fetch() should retain FOR SHARE concurrency.');
        $this->assertSame('forUpdate', $runCase(true), 'R40-F1: Nested-tx TokensProvider::fetch() must use FOR UPDATE to prevent S->X AB-BA deadlock.');
    }

    public function testRound40F2PartialLoadSaveDeleteAndNotStorableAccessSkipRdbLoader(): void
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'order' => ['type' => AttributeType::INT],
                'description' => ['type' => AttributeType::TEXT],
                'parentName' => ['type' => AttributeType::FOREIGN, 'relation' => 'parent', 'foreign' => 'name'],
                'teamsIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                'modifiedAt' => ['type' => AttributeType::DATETIME],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];

        $loadCalls = 0;
        $loader = $this->createMock(Loader::class);
        $loader->method('load')->willReturnCallback(static function (Entity $e) use (&$loadCalls): void {
            $loadCalls++;
            if (!$e->has('description')) {
                $e->setFetched('description', 'Loaded DB desc');
                $e->set('description', 'Loaded DB desc');
            }
            if (!$e->has('parentName')) {
                $e->setFetched('parentName', 'Parent X');
                $e->set('parentName', 'Parent X');
            }
        });

        // 1. BaseMapper::update() & BaseMapper::delete() on partially loaded entity must NOT trigger RDBLoader::load()!
        $entity = new BaseEntity('DocumentFolder', $defs, null, null, null, $loader);
        $entity->set(['id' => 'f-1', 'order' => 1]);
        $entity->setAsFetched();
        $entity->setAsPartiallyLoaded();
        $entity->set('order', 5);

        $executedQueries = [];
        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(function ($q) use (&$executedQueries): PDOStatement {
            $executedQueries[] = $q;

            return $this->createMock(PDOStatement::class);
        });

        $mapper = new BaseMapper(
            $this->createMock(\PDO::class),
            $this->createMock(OrmEntityFactory::class),
            $this->createMock(CollectionFactory::class),
            $this->createMock(OrmMetadata::class),
            $executor,
        );

        $mapper->update($entity);
        $this->assertSame(0, $loadCalls, 'R40-F2: BaseMapper::update() on partially loaded entity must NOT trigger RDBLoader::load().');
        $this->assertCount(1, $executedQueries);
        $this->assertInstanceOf(Update::class, $executedQueries[0]);
        $this->assertSame(['order' => 5], $executedQueries[0]->getRaw()['set']);

        // BaseMapper::delete() on partially loaded entity (without deleted loaded) must NOT trigger RDBLoader::load()!
        $entityDel = new BaseEntity('Attachment', $defs, null, null, null, $loader);
        $entityDel->set(['id' => 'a-1', 'order' => 1]);
        $entityDel->setAsFetched();
        $entityDel->setAsPartiallyLoaded();
        $mapper->delete($entityDel);
        $this->assertSame(0, $loadCalls, 'R40-F2: BaseMapper::delete() on partially loaded entity must NOT trigger RDBLoader::load().');
        $this->assertCount(2, $executedQueries);
        $this->assertTrue($executedQueries[1]->getRaw()['set']['deleted']);

        // 2. Database::processCreatedAndModifiedFieldsSave() must NOT trigger RDBLoader::load()!
        $entityMod = new BaseEntity('DocumentFolder', $defs, null, null, null, $loader);
        $entityMod->set(['id' => 'f-2', 'order' => 2]);
        $entityMod->setAsFetched();
        $entityMod->setAsPartiallyLoaded();
        $entityMod->set('order', 9);

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('hasUser')->willReturn(false);

        $dbRepo = new class (
            'DocumentFolder',
            $this->createMock(EntityManager::class),
            $this->createMock(EntityFactory::class),
            $this->createMock(AppMetadata::class),
            $this->createMock(HookManager::class),
            $appState,
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            null,
        ) extends Database {};

        $rm = new ReflectionMethod(Database::class, 'processCreatedAndModifiedFieldsSave');
        $rm->invoke($dbRepo, $entityMod, []);
        $this->assertSame(0, $loadCalls, 'R40-F2: Database::processCreatedAndModifiedFieldsSave() must NOT trigger RDBLoader::load().');
        $this->assertTrue($entityMod->has('modifiedAt'), 'R40-F2: Modified change must still set modifiedAt.');

        // 2b. #143 R1 Blocker #1: Calling $mapper->update($entityMod) AFTER processCreatedAndModifiedFieldsSave() sets
        //     unloaded modifiedAt must NOT trigger RDBLoader::load() via hasFetched('modifiedAt')!
        $mapper->update($entityMod);
        $this->assertSame(0, $loadCalls, '#143 R1 Blocker #1: BaseMapper::update() after setting unloaded modifiedAt must NOT trigger RDBLoader::load().');
        $this->assertCount(3, $executedQueries);
        $this->assertSame(9, $executedQueries[2]->getRaw()['set']['order']);
        $this->assertArrayHasKey('modifiedAt', $executedQueries[2]->getRaw()['set']);

        // 2c. #143 R1 Blocker #1: beforeRemove()-style set('modifiedAt') + set('deleted', false) before $mapper->delete()
        //     must NOT trigger RDBLoader::load()!
        $entityDelAfterHook = new BaseEntity('Attachment', $defs, null, null, null, $loader);
        $entityDelAfterHook->set(['id' => 'a-2']);
        $entityDelAfterHook->setAsFetched();
        $entityDelAfterHook->setAsPartiallyLoaded();
        $entityDelAfterHook->set('modifiedAt', '2026-12-07 00:00:00');
        $entityDelAfterHook->set('deleted', false);
        $mapper->delete($entityDelAfterHook);
        $this->assertSame(0, $loadCalls, '#143 R1 Blocker #1: BaseMapper::delete() after writing unloaded modifiedAt/deleted must NOT trigger RDBLoader::load().');
        $this->assertCount(4, $executedQueries);
        $this->assertTrue($executedQueries[3]->getRaw()['set']['deleted']);
        $this->assertSame('2026-12-07 00:00:00', $executedQueries[3]->getRaw()['set']['modifiedAt']);

        // 2d. #143 R1 Blocker #1: Writing an unselected storable attribute (non-null and null) on select(['id']) entity
        //     through both processCreatedAndModifiedFieldsSave() and $mapper->update() must NOT trigger RDBLoader::load().
        $entityUnselected = new BaseEntity('DocumentFolder', $defs, null, null, null, $loader);
        $entityUnselected->set(['id' => 'f-unselected']);
        $entityUnselected->setAsFetched();
        $entityUnselected->setAsPartiallyLoaded();
        $entityUnselected->set('description', 'Fresh Unselected');
        $rm->invoke($dbRepo, $entityUnselected, []);
        $mapper->update($entityUnselected);
        $this->assertSame(0, $loadCalls, '#143 R1 Blocker #1: Writing unselected description + update() must NOT trigger RDBLoader::load().');
        $this->assertCount(5, $executedQueries);
        $this->assertSame('Fresh Unselected', $executedQueries[4]->getRaw()['set']['description']);

        $entityUnselectedNull = new BaseEntity('DocumentFolder', $defs, null, null, null, $loader);
        $entityUnselectedNull->set(['id' => 'f-unselected-null']);
        $entityUnselectedNull->setAsFetched();
        $entityUnselectedNull->setAsPartiallyLoaded();
        $entityUnselectedNull->set('description', null);
        $mapper->update($entityUnselectedNull);
        $this->assertSame(0, $loadCalls, '#143 R1 Blocker #1: Writing null to unselected description + update() must NOT trigger RDBLoader::load().');
        $this->assertCount(6, $executedQueries);
        $this->assertArrayHasKey('description', $executedQueries[5]->getRaw()['set']);
        $this->assertNull($executedQueries[5]->getRaw()['set']['description']);

        // 3. Accessing notStorable without select (e.g. teamsIds) must NOT trigger RDBLoader::load() for has/get/hasFetched/getFetched,
        //    while accessing unloaded storable/FOREIGN attributes STILL lazy-loads normally (BC).
        $entityAccess = new BaseEntity('DocumentFolder', $defs, null, null, null, $loader);
        $entityAccess->set(['id' => 'f-3', 'order' => 3]);
        $entityAccess->setAsFetched();
        $entityAccess->setAsPartiallyLoaded();

        $this->assertFalse($entityAccess->has('teamsIds'));
        $this->assertNull($entityAccess->get('teamsIds'));
        $this->assertFalse($entityAccess->hasFetched('teamsIds'));
        $this->assertNull($entityAccess->getFetched('teamsIds'));
        $this->assertSame(0, $loadCalls, 'R40-F2: Checking notStorable teamsIds (no select) must NOT trigger RDBLoader::load().');

        // Positive BC control: accessing unloaded FOREIGN parentName STILL lazy-loads!
        $this->assertSame('Parent X', $entityAccess->get('parentName'));
        $this->assertSame(1, $loadCalls);
    }

    public function testRound40F4EmailSubjectRestrictionPropagatesToEmailName(): void
    {
        $meta = $this->createMock(AppMetadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key, mixed $default = null): mixed {
            if ($key === ['entityDefs']) {
                return [Email::ENTITY_TYPE => []];
            }
            if ($key === ['entityAcl']) {
                return [Email::ENTITY_TYPE => []];
            }
            if ($key === ['entityDefs', Email::ENTITY_TYPE, 'fields']) {
                return [
                    'name' => ['type' => 'varchar'],
                    'subject' => ['type' => 'varchar', 'notStorable' => true],
                ];
            }
            if ($key === ['entityAcl', Email::ENTITY_TYPE, 'fields']) {
                return [
                    'subject' => ['readOnly' => true],
                ];
            }
            if ($key === ['entityAcl', Email::ENTITY_TYPE, 'fields', 'subject', GlobalRestriction::TYPE_READ_ONLY]) {
                return true;
            }
            if ($key === ['entityAcl', Email::ENTITY_TYPE, 'links'] || $key === ['entityDefs', Email::ENTITY_TYPE, 'links']) {
                return [];
            }
            if ($key === ['entityDefs', Email::ENTITY_TYPE, 'fields', 'name', 'type'] || $key === ['entityDefs', Email::ENTITY_TYPE, 'fields', 'subject', 'type']) {
                return 'varchar';
            }
            if ($key === ['scopes', Email::ENTITY_TYPE, 'object'] || $key === ['scopes', Email::ENTITY_TYPE, 'entity']) {
                return true;
            }
            if ($key === 'scopes') {
                return [Email::ENTITY_TYPE => ['entity' => true, 'object' => true]];
            }

            return $default;
        });

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getEntityTypeFieldList')->willReturn(['name', 'subject']);
        $fieldUtil->method('getAttributeList')->willReturnCallback(static fn (string $s, string $f): array => [$f]);
        $fieldUtil->method('getFieldType')->willReturn('varchar');

        // 1. DataBuilder (Role fieldTable Email.subject read=no, edit=no -> Email.name read=no, edit=no)
        $table = $this->createMock(Table::class);
        $table->method('getFieldData')->willReturnCallback(
            static fn (string $s, string $f): FieldData => $f === 'subject'
                ? FieldData::fromRaw((object) ['read' => Table::LEVEL_NO, 'edit' => Table::LEVEL_NO])
                : FieldData::fromRaw((object) ['read' => Table::LEVEL_YES, 'edit' => Table::LEVEL_YES])
        );

        $metaProvider = $this->createMock(\Espo\Core\Acl\Map\MetadataProvider::class);
        $metaProvider->method('isScopeEntity')->willReturn(true);
        $metaProvider->method('getScopeFieldList')->willReturn(['name', 'subject']);
        $builder = new DataBuilder($metaProvider, $fieldUtil);
        $rmField = new ReflectionMethod(DataBuilder::class, 'getScopeFieldData');
        $fieldData = $rmField->invoke($builder, $table, Email::ENTITY_TYPE);

        $this->assertObjectHasProperty('name', $fieldData, 'R40-F4: Restricting Email.subject must propagate to Email.name in DataBuilder.');
        $this->assertSame(Table::LEVEL_NO, $fieldData->name->read);
        $this->assertSame(Table::LEVEL_NO, $fieldData->name->edit);

        // 2. GlobalRestriction (entityAcl.Email.fields.subject.readOnly=true -> Email.name readOnly)
        $capturedLoader = null;
        $cacheAccess = $this->createMock(\Espo\Core\Utils\Cache\DataCacheAccess::class);
        $cacheAccess->method('init')->willReturnCallback(static function (string $key, Closure $loader) use (&$capturedLoader): void {
            $capturedLoader = $loader;
        });
        $cacheAccess->method('get')->willReturnCallback(static function () use (&$capturedLoader): mixed {
            return $capturedLoader();
        });
        $gr = new GlobalRestriction($meta, $fieldUtil, $cacheAccess);
        $roFields = $gr->getScopeRestrictedFieldList(Email::ENTITY_TYPE, GlobalRestriction::TYPE_READ_ONLY);
        $this->assertContains('name', $roFields, 'R40-F4: Restricting Email.subject in entityAcl must propagate to Email.name in GlobalRestriction.');
    }

    public function testQa0556High1AfterSaveKeepDirtyAuditedForeignAndStagedRelationsPreservePreUpdateState(): void
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'description' => ['type' => AttributeType::TEXT],
                'tags' => ['type' => AttributeType::JSON_ARRAY],
                'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                'assignedUserName' => ['type' => AttributeType::FOREIGN, 'relation' => 'assignedUser', 'foreign' => 'name'],
                'modifiedAt' => ['type' => AttributeType::DATETIME],
                'modifiedById' => ['type' => AttributeType::FOREIGN_ID],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'relations' => [
                'assignedUser' => ['type' => RelationType::BELONGS_TO, 'entity' => 'User', 'key' => 'assignedUserId'],
            ],
        ];

        $makeEnv = function (array $initialDbRow, bool $hooksDisabled = false, array $auditedFields = [], bool $readForeignInAfterSave = true) use ($defs): object {
            $state = (object) [
                'dbRow' => $initialDbRow,
                'loadCalls' => 0,
                'obs' => [],
                'repo' => null,
                'loader' => null,
            ];

            $loader = $this->createMock(Loader::class);
            $loader->method('load')->willReturnCallback(static function (Entity $e, array $clearedMap) use ($state): void {
                $state->loadCalls++;
                if ($state->dbRow === null || ($state->dbRow['deleted'] ?? false) === true) {
                    return;
                }
                foreach ($state->dbRow as $attr => $val) {
                    if (!$e->hasFetched($attr)) {
                        $e->setFetched($attr, $val);
                    }
                    if (!$e->has($attr) && !($clearedMap[$attr] ?? false)) {
                        $e->set($attr, $val);
                    }
                }
            });

            $mapper = $this->createMock(RDBMapper::class);
            $mapper->method('update')->willReturnCallback(static function (Entity $e) use ($state): void {
                if ($state->dbRow === null) {
                    return;
                }
                foreach ($e->getAttributeList() as $attr) {
                    if ($attr === 'id') {
                        continue;
                    }
                    if ($e->getAttributeType($attr) === Entity::FOREIGN || $e->getAttributeParam($attr, 'notStorable')) {
                        continue;
                    }
                    if ($e instanceof BaseEntity && $e->isPartiallyLoaded() && !$e->hasLoadedAttribute($attr)) {
                        continue;
                    }
                    if ($e->has($attr)) {
                        $state->dbRow[$attr] = $e->get($attr);
                    }
                }
                // Simulate DB foreign-join resolution reflecting updated FK after UPDATE!
                if (isset($state->dbRow['assignedUserId'])) {
                    $state->dbRow['assignedUserName'] = $state->dbRow['assignedUserId'] === 'u2' ? 'User Two' : 'User One';
                }
            });

            $tm = $this->createMock(TransactionManager::class);
            $tm->method('isStarted')->willReturn(false);

            $em = $this->createMock(EntityManager::class);
            $em->method('getMapper')->willReturn($mapper);
            $em->method('getTransactionManager')->willReturn($tm);
            $em->method('getDefs')->willReturn($this->createMock(Defs::class));

            $meta = $this->createMock(AppMetadata::class);
            $meta->method('get')->willReturnCallback(static function (mixed $key, mixed $default = null) use ($auditedFields): mixed {
                if (is_array($key) && count($key) === 5 && $key[0] === 'entityDefs' && $key[2] === 'fields' && $key[4] === 'audited') {
                    return in_array($key[3], $auditedFields, true);
                }

                return $default;
            });

            $hookManager = $this->createMock(HookManager::class);
            $hookManager->method('process')->willReturnCallback(static function (string $scope, string $type, Entity $e) use ($state, $readForeignInAfterSave): void {
                if ($type === 'afterSave') {
                    $state->obs[] = [
                        'descChanged' => $e->isAttributeChanged('description'),
                        'descFetched' => $e->getFetched('description'),
                        'tagsChanged' => $e->isAttributeChanged('tags'),
                        'tagsFetched' => $e->getFetched('tags'),
                        'modChanged' => $e->isAttributeChanged('modifiedAt'),
                        'modFetched' => $e->getFetched('modifiedAt'),
                        'assignedUserNameFetched' => $readForeignInAfterSave ? $e->getFetched('assignedUserName') : null,
                    ];
                }
            });

            $appState = $this->createMock(ApplicationState::class);
            $appState->method('hasUser')->willReturn(false);

            $repo = new class (
                'Account',
                $em,
                $this->createMock(EntityFactory::class),
                $meta,
                $hookManager,
                $appState,
                $this->createMock(RecordIdGenerator::class),
                $this->createMock(SystemUser::class),
                null,
                $hooksDisabled,
            ) extends Database {
                public function __construct(
                    string $entityType,
                    EntityManager $em,
                    EntityFactory $ef,
                    AppMetadata $meta,
                    HookManager $hm,
                    ApplicationState $as,
                    RecordIdGenerator $idGen,
                    SystemUser $sysUser,
                    ?RelationsMap $relationsMap,
                    bool $hooksDisabled,
                ) {
                    $this->hooksDisabled = $hooksDisabled;
                    parent::__construct($entityType, $em, $ef, $meta, $hm, $as, $idGen, $sysUser, $relationsMap);
                }
            };

            $state->repo = $repo;
            $state->loader = $loader;

            return $state;
        };

        $baseRow = [
            'id' => 'acc-1',
            'name' => 'Old Name',
            'description' => 'Old Desc',
            'tags' => ['old'],
            'assignedUserId' => 'u1',
            'assignedUserName' => 'User One',
            'modifiedAt' => '2026-01-01 00:00:00',
            'modifiedById' => 'u0',
            'deleted' => false,
        ];

        // 1a. Unfetched storable writes + afterSave -> MUST see pre-UPDATE fetched values & isAttributeChanged === true
        $envA = $makeEnv($baseRow);
        $e1 = new BaseEntity('Account', $defs, null, null, null, $envA->loader);
        $e1->set(['id' => 'acc-1', 'name' => 'Old Name']);
        $e1->setAsFetched();
        $e1->setAsPartiallyLoaded();
        $e1->set(['description' => 'New Desc', 'tags' => ['new']]);
        $envA->repo->save($e1);

        $this->assertCount(1, $envA->obs);
        $this->assertTrue($envA->obs[0]['descChanged'], 'QA 05:56 HIGH-1: afterSave must see isAttributeChanged(description) === true on partial-load write.');
        $this->assertSame('Old Desc', $envA->obs[0]['descFetched'], 'QA 05:56 HIGH-1: afterSave must see pre-UPDATE getFetched(description), not post-UPDATE value.');
        $this->assertTrue($envA->obs[0]['tagsChanged']);
        $this->assertSame(['old'], $envA->obs[0]['tagsFetched']);
        $this->assertTrue($envA->obs[0]['modChanged']);
        $this->assertSame('2026-01-01 00:00:00', $envA->obs[0]['modFetched']);

        // 1b. Selected-only write (name) still writes unfetched modifiedAt -> afterSave must see pre-UPDATE modifiedAt
        $envB = $makeEnv($baseRow);
        $e2 = new BaseEntity('Account', $defs, null, null, null, $envB->loader);
        $e2->set(['id' => 'acc-1', 'name' => 'Old Name']);
        $e2->setAsFetched();
        $e2->setAsPartiallyLoaded();
        $e2->set('name', 'New Name');
        $envB->repo->save($e2);
        $this->assertTrue($envB->obs[0]['modChanged'], 'QA 05:56 HIGH-1: Selected-only write updating unfetched modifiedAt must preserve old modifiedAt in afterSave.');
        $this->assertSame('2026-01-01 00:00:00', $envB->obs[0]['modFetched']);

        // 1c. SaveOption::KEEP_DIRTY + SKIP_ALL -> must still preserve pre-UPDATE fetched values
        $envC = $makeEnv($baseRow);
        $e3 = new BaseEntity('Account', $defs, null, null, null, $envC->loader);
        $e3->set(['id' => 'acc-1', 'name' => 'Old Name']);
        $e3->setAsFetched();
        $e3->setAsPartiallyLoaded();
        $e3->set('description', 'KeepDirty Desc');
        $envC->repo->save($e3, [SaveOption::KEEP_DIRTY => true, SaveOption::SKIP_ALL => true]);
        $this->assertTrue($e3->isAttributeChanged('description'), 'QA 05:56 HIGH-1: KEEP_DIRTY must preserve isAttributeChanged === true after partial-load save.');
        $this->assertSame('Old Desc', $e3->getFetched('description'));

        // 1d. Own-table complete entity changing audited belongsTo FK -> afterSave must see pre-UPDATE assignedUserName ('User One', not 'User Two')
        $envD = $makeEnv($baseRow, false, ['assignedUser']);
        $e4 = new BaseEntity('Account', $defs, null, null, null, $envD->loader);
        $e4->set([
            'id' => 'acc-1',
            'name' => 'Old Name',
            'description' => 'Old Desc',
            'tags' => ['old'],
            'assignedUserId' => 'u1',
            'modifiedAt' => '2026-01-01 00:00:00',
            'modifiedById' => 'u0',
            'deleted' => false,
        ]);
        $e4->setAsFetched();
        $e4->setAsPartiallyLoaded();
        $e4->set('assignedUserId', 'u2');
        $envD->repo->save($e4);
        $this->assertSame('User One', $envD->obs[0]['assignedUserNameFetched'], 'Audited belongsTo FK change on own-table complete entity must preserve pre-UPDATE FOREIGN name.');

        // 1e. Staged RDBRelations must survive loadPartiallyLoaded() when RDBLoader hydrates unloaded FK columns
        $stagedTarget = new BaseEntity('User', ['attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]]]);
        $stagedTarget->set(['id' => 'u-staged', 'name' => 'Staged User']);
        $relDef = $this->createMock(\Espo\ORM\Defs\RelationDefs::class);
        $relDef->method('getType')->willReturn(RelationType::BELONGS_TO);
        $relDef->method('getParam')->willReturn(null);
        $entDef = $this->createMock(\Espo\ORM\Defs\EntityDefs::class);
        $entDef->method('hasRelation')->willReturn(true);
        $entDef->method('getRelation')->willReturn($relDef);
        $entDef->method('tryGetRelation')->willReturn($relDef);
        $relDefs = $this->createMock(Defs::class);
        $relDefs->method('hasEntity')->willReturn(true);
        $relDefs->method('getEntity')->willReturn($entDef);
        $relEm = $this->createMock(EntityManager::class);
        $relEm->method('getDefs')->willReturn($relDefs);
        $relations = new RDBRelations($relEm);
        $e5 = new BaseEntity('Account', $defs, null, null, $relations, $envA->loader);
        $relations->setEntity($e5);
        $e5->set(['id' => 'acc-1', 'name' => 'Old Name']);
        $e5->setAsFetched();
        $e5->setAsPartiallyLoaded();
        $relations->set('assignedUser', $stagedTarget);
        $e5->ensureFullyLoaded();
        $this->assertSame($stagedTarget, $relations->getSet('assignedUser'), 'loadPartiallyLoaded() must preserve staged RDBRelations::$setData across FK hydration.');

        // 1f. Zero-RDBLoader N+1 preservation on FOR UPDATE hot paths:
        //     - Own-table complete entity without audited FK changes (OAuthAccount / CategoryTree)
        $envHot1 = $makeEnv($baseRow, false, [], false);
        $eHot1 = new BaseEntity('Account', $defs, null, null, null, $envHot1->loader);
        $eHot1->set([
            'id' => 'acc-1',
            'name' => 'Old Name',
            'description' => 'Old Desc',
            'tags' => ['old'],
            'assignedUserId' => 'u1',
            'modifiedAt' => '2026-01-01 00:00:00',
            'modifiedById' => 'u0',
            'deleted' => false,
        ]);
        $eHot1->setAsFetched();
        $eHot1->setAsPartiallyLoaded();
        $eHot1->set('description', 'OwnTable Updated');
        $envHot1->repo->save($eHot1);
        $this->assertSame(0, $envHot1->loadCalls, '#143 hot path: Own-table complete non-audited save must execute 0 RDBLoader::load() calls.');

        //     - Subset partial save with SKIP_HOOKS (Pipeline\MoveService::reOrderInternal) & hooksDisabled (QueueUtil)
        $envHot2 = $makeEnv($baseRow, false, []);
        $eHot2 = new BaseEntity('Account', $defs, null, null, null, $envHot2->loader);
        $eHot2->set(['id' => 'acc-1', 'name' => 'Old Name']);
        $eHot2->setAsFetched();
        $eHot2->setAsPartiallyLoaded();
        $eHot2->set('name', 'Reordered');
        $envHot2->repo->save($eHot2, [SaveOption::SKIP_HOOKS => true]);
        $this->assertSame(0, $envHot2->loadCalls, '#143 hot path: Plain Database save with SKIP_HOOKS must execute 0 RDBLoader::load() calls.');

        $envHot3 = $makeEnv($baseRow, true, []);
        $eHot3 = new BaseEntity('Account', $defs, null, null, null, $envHot3->loader);
        $eHot3->set(['id' => 'acc-1', 'name' => 'Old Name']);
        $eHot3->setAsFetched();
        $eHot3->setAsPartiallyLoaded();
        $eHot3->set('description', 'Failed status');
        $envHot3->repo->save($eHot3);
        $this->assertSame(0, $envHot3->loadCalls, '#143 hot path: hooksDisabled entity (Job/QueueUtil) partial save must execute 0 RDBLoader::load() calls.');
    }

    public function testQa0556High2PartialRemovePreloadsAndRdbLoaderWithDeletedFallbackAndR42F3ForeignGuard(): void
    {
        $attDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'sourceId' => ['type' => AttributeType::VARCHAR],
                'storage' => ['type' => AttributeType::VARCHAR],
                'storageFilePath' => ['type' => AttributeType::VARCHAR],
                'type' => ['type' => AttributeType::VARCHAR],
                'createdById' => ['type' => AttributeType::FOREIGN_ID],
                'createdByName' => ['type' => AttributeType::FOREIGN, 'relation' => 'createdBy', 'foreign' => 'name'],
                'modifiedAt' => ['type' => AttributeType::DATETIME],
                'modifiedById' => ['type' => AttributeType::FOREIGN_ID],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];

        $dbRow = [
            'id' => 'att-1',
            'sourceId' => 'src-shared',
            'storage' => 'S3',
            'storageFilePath' => 'bucket/secret.pdf',
            'type' => 'application/pdf',
            'createdById' => 'u1',
            'createdByName' => 'Alice',
            'modifiedAt' => '2026-01-01 00:00:00',
            'modifiedById' => 'u1',
            'deleted' => false,
        ];
        $loadCalls = 0;

        $loader = $this->createMock(Loader::class);
        $loader->method('load')->willReturnCallback(static function (Entity $e, array $clearedMap) use (&$dbRow, &$loadCalls): void {
            $loadCalls++;
            // Emulate getEntityById(): returns null once deleted=1!
            if ($dbRow['deleted'] === true) {
                return;
            }
            foreach ($dbRow as $attr => $val) {
                if (!$e->hasFetched($attr)) {
                    $e->setFetched($attr, $val);
                }
                if (!$e->has($attr) && !($clearedMap[$attr] ?? false)) {
                    $e->set($attr, $val);
                }
            }
        });

        $mapper = $this->createMock(RDBMapper::class);
        $mapper->method('delete')->willReturnCallback(static function (Entity $e) use (&$dbRow): void {
            $dbRow['deleted'] = true;
            $e->set('deleted', true);
        });

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(false);

        $em = $this->createMock(EntityManager::class);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($this->createMock(Defs::class));

        $afterRemoveValues = null;
        $hookManager = $this->createMock(HookManager::class);
        $hookManager->method('process')->willReturnCallback(static function (string $scope, string $type, Entity $e) use (&$afterRemoveValues): void {
            if ($type === 'afterRemove') {
                $afterRemoveValues = [
                    'sourceId' => $e->get('sourceId'),
                    'storage' => $e->get('storage'),
                    'storageFilePath' => $e->get('storageFilePath'),
                    'type' => $e->get('type'),
                ];
            }
        });

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('hasUser')->willReturn(false);

        $repo = new class (
            'Attachment',
            $em,
            $this->createMock(EntityFactory::class),
            $this->createMock(AppMetadata::class),
            $hookManager,
            $appState,
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            null,
        ) extends Database {};

        // 2a. Subset partial Attachment (select(['id'])) removed -> afterRemove MUST see real sourceId/storage/storageFilePath/type!
        $attPartial = new BaseEntity('Attachment', $attDefs, null, null, null, $loader);
        $attPartial->set(['id' => 'att-1']);
        $attPartial->setAsFetched();
        $attPartial->setAsPartiallyLoaded();
        $repo->remove($attPartial);

        $this->assertSame([
            'sourceId' => 'src-shared',
            'storage' => 'S3',
            'storageFilePath' => 'bucket/secret.pdf',
            'type' => 'application/pdf',
        ], $afterRemoveValues, 'QA 05:56 HIGH-2: Partial-load Attachment remove must preload before deleted=1 so afterRemove sees real storage metadata.');

        // 2b. Own-table complete Attachment (DataPrivacy\Erasor hot path) -> 0 RDBLoader::load() calls!
        $dbRow['deleted'] = false;
        $loadCalls = 0;
        $afterRemoveValues = null;
        $attOwnComplete = new BaseEntity('Attachment', $attDefs, null, null, null, $loader);
        $attOwnComplete->set([
            'id' => 'att-1',
            'sourceId' => 'src-shared',
            'storage' => 'S3',
            'storageFilePath' => 'bucket/secret.pdf',
            'type' => 'application/pdf',
            'createdById' => 'u1',
            'modifiedAt' => '2026-01-01 00:00:00',
            'modifiedById' => 'u1',
            'deleted' => false,
        ]);
        $attOwnComplete->setAsFetched();
        $attOwnComplete->setAsPartiallyLoaded();
        $repo->remove($attOwnComplete);
        $this->assertSame(0, $loadCalls, '#143 Erasor hot path: Own-table complete Attachment remove must execute 0 RDBLoader::load() calls.');
        $this->assertSame('S3', $afterRemoveValues['storage'] ?? null);

        // 2c. Real RDBLoader::load() targeted withDeleted() fallback ONLY when deleted === true in memory
        $loadedDeletedRow = new BaseEntity('Attachment', $attDefs);
        $loadedDeletedRow->set(['id' => 'att-1', 'createdByName' => 'Alice', 'deleted' => true]);
        $selectOneCalls = 0;
        $selectOneWithDeleted = false;
        $loaderMapper = $this->createMock(RDBMapper::class);
        $loaderMapper->method('selectOne')->willReturnCallback(static function (Select $q) use (&$selectOneCalls, &$selectOneWithDeleted, $loadedDeletedRow): Entity {
            $selectOneCalls++;
            $selectOneWithDeleted = (bool) ($q->getRaw()['withDeleted'] ?? false);

            return $loadedDeletedRow;
        });
        $loaderEm = $this->createMock(EntityManager::class);
        $loaderEm->method('getEntityById')->willReturn(null);
        $loaderEm->method('getMapper')->willReturn($loaderMapper);
        $rdbLoader = new RDBLoader($loaderEm);

        $activeEntity = new BaseEntity('Attachment', $attDefs);
        $activeEntity->set(['id' => 'att-1', 'deleted' => false]);
        $activeEntity->setAsFetched();
        $rdbLoader->load($activeEntity, []);
        $this->assertSame(0, $selectOneCalls, 'RDBLoader must NOT fall back to withDeleted() for non-deleted entities.');

        $deletedEntity = new BaseEntity('Attachment', $attDefs);
        $deletedEntity->set(['id' => 'att-1', 'deleted' => false]);
        $deletedEntity->setAsFetched();
        $deletedEntity->set('deleted', true);
        $rdbLoader->load($deletedEntity, []);
        $this->assertSame(1, $selectOneCalls, 'RDBLoader must fall back to withDeleted() when deleted===true in memory.');
        $this->assertTrue($selectOneWithDeleted);
        $this->assertSame('Alice', $deletedEntity->get('createdByName'));

        // 2d. R42-F3: Database::processCreatedAndModifiedFieldsSave() skips unfetched Entity::FOREIGN without triggering RDBLoader or stamping modifiedAt!
        $loadCallsForeign = 0;
        $loaderForeign = $this->createMock(Loader::class);
        $loaderForeign->method('load')->willReturnCallback(static function () use (&$loadCallsForeign): void {
            $loadCallsForeign++;
        });
        $eForeign = new BaseEntity('Attachment', $attDefs, null, null, null, $loaderForeign);
        $eForeign->set(['id' => 'att-2']);
        $eForeign->setAsFetched();
        $eForeign->setAsPartiallyLoaded();
        $eForeign->set('createdByName', 'Alice');
        $rm = new ReflectionMethod(Database::class, 'processCreatedAndModifiedFieldsSave');
        $rm->invoke($repo, $eForeign, []);
        $this->assertSame(0, $loadCallsForeign, 'R42-F3: Setting unfetched Entity::FOREIGN must NOT trigger RDBLoader::load().');
        $this->assertFalse($eForeign->hasLoadedAttribute('modifiedAt'), 'R42-F3: Setting unfetched Entity::FOREIGN alone must NOT stamp modifiedAt.');
    }

    public function testQa0542High1LoadPartiallyLoadedPreservesWrittenMapAndLoadedRelationsCache(): void
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'emailAddress' => ['type' => AttributeType::VARCHAR],
                'emailAddressIsOptedOut' => ['type' => AttributeType::BOOL],
                'emailAddressIsInvalid' => ['type' => AttributeType::BOOL],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'accountName' => ['type' => AttributeType::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                'otherId' => ['type' => AttributeType::FOREIGN_ID],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId'],
                'other' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'otherId'],
            ],
        ];

        $accDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ];

        $dbRow = [
            'id' => 'c-1',
            'emailAddress' => 'old@example.com',
            'emailAddressIsOptedOut' => true,
            'emailAddressIsInvalid' => true,
            'accountId' => 'acc-1',
            'accountName' => 'Old Account',
            'otherId' => 'acc-other',
        ];

        $loader = $this->createMock(Loader::class);
        $loader->method('load')->willReturnCallback(static function (Entity $e, array $clearedMap) use ($dbRow): void {
            foreach ($dbRow as $attr => $val) {
                if (!$e->hasFetched($attr)) {
                    $e->setFetched($attr, $val);
                }
                if (!$e->has($attr) && !($clearedMap[$attr] ?? false)) {
                    $e->set($attr, $val);
                }
            }
        });

        $contactRelDefs = $this->createMock(RelationDefs::class);
        $contactRelDefs->method('getType')->willReturn(Entity::BELONGS_TO);
        $contactRelDefs->method('getParam')->willReturn('name');

        $contactEntityDefs = $this->createMock(EntityDefs::class);
        $contactEntityDefs->method('tryGetRelation')->willReturn($contactRelDefs);
        $contactEntityDefs->method('getRelation')->willReturn($contactRelDefs);

        $defsMock = $this->createMock(Defs::class);
        $defsMock->method('tryGetEntity')->willReturn($contactEntityDefs);
        $defsMock->method('getEntity')->willReturn($contactEntityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defsMock);

        $relations = new RDBRelations($em);
        $contact = new BaseEntity('Contact', $defs, $em, null, $relations, $loader);
        $relations->setEntity($contact);

        $contact->set(['id' => 'c-1', 'emailAddress' => 'old@example.com', 'otherId' => 'acc-other']);
        $contact->setAsFetched();
        $contact->setAsPartiallyLoaded();

        // Pre-populate unrelated loaded relation cache (LOW-2) + staged set relation + user emailAddress write (HIGH-1)
        $cachedOther = new BaseEntity('Account', $accDefs);
        $cachedOther->set(['id' => 'acc-other', 'name' => 'Cached Other']);
        $relations->setLoaded('other', $cachedOther);

        $accNew = new BaseEntity('Account', $accDefs);
        $accNew->set(['id' => 'acc-2', 'name' => 'New Account']);
        $relations->set('account', $accNew);

        $contact->set('emailAddress', 'new@example.com');

        // Trigger partial load hydration (as RDBRepository::saveInternal() does before update)
        $contact->ensureFullyLoaded();

        // HIGH-1: DB hydration must NOT pollute writtenMap (otherwise EmailAddress\Saver overwrites optOut/invalid!)
        $this->assertTrue($contact->isAttributeWritten('emailAddress'), 'User-written emailAddress must remain marked written.');
        $this->assertFalse(
            $contact->isAttributeWritten('emailAddressIsOptedOut'),
            'QA 05:42 HIGH-1: RDBLoader hydration must NOT mark emailAddressIsOptedOut as written.'
        );
        $this->assertFalse(
            $contact->isAttributeWritten('emailAddressIsInvalid'),
            'QA 05:42 HIGH-1: RDBLoader hydration must NOT mark emailAddressIsInvalid as written.'
        );
        $this->assertTrue($contact->get('emailAddressIsOptedOut'), 'Hydrated DB value must still be readable.');
        $this->assertTrue($contact->getFetched('emailAddressIsOptedOut'), 'Hydrated fetched value must still be set.');

        // LOW-2: Unrelated cached loaded relation must NOT be wiped by restoreSetData() during loadPartiallyLoaded()
        $this->assertTrue($relations->isSet('account'), 'Staged set relation must remain preserved.');
        $this->assertSame($accNew, $relations->getSet('account'));
        $this->assertSame(
            $cachedOther,
            $relations->getOne('other'),
            'QA 05:42 LOW-2: loadPartiallyLoaded() must preserve unrelated cached loaded relations in RDBRelations::$data.'
        );
    }

    public function testQa0542Medium1AndLow1ObjectScopeNonAuditedBelongsToPreloadsAndSkipHooksRemoveSkipsLoad(): void
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'accountName' => ['type' => AttributeType::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                'modifiedAt' => ['type' => AttributeType::DATETIME],
                'modifiedById' => ['type' => AttributeType::FOREIGN_ID],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId'],
            ],
        ];

        $dbRow = [
            'id' => 'c-1',
            'name' => 'Jane',
            'accountId' => 'acc-1',
            'accountName' => 'Old Account',
            'modifiedAt' => '2026-01-01 00:00:00',
            'modifiedById' => 'u1',
            'deleted' => false,
        ];
        $loadCalls = 0;

        $loader = $this->createMock(Loader::class);
        $loader->method('load')->willReturnCallback(static function (Entity $e, array $clearedMap) use (&$dbRow, &$loadCalls): void {
            $loadCalls++;
            foreach ($dbRow as $attr => $val) {
                if (!$e->hasFetched($attr)) {
                    $e->setFetched($attr, $val);
                }
                if (!$e->has($attr) && !($clearedMap[$attr] ?? false)) {
                    $e->set($attr, $val);
                }
            }
        });

        $mapper = $this->createMock(RDBMapper::class);
        $mapper->method('update')->willReturnCallback(static function (Entity $e) use (&$dbRow): void {
            $dbRow['accountId'] = $e->get('accountId');
            $dbRow['accountName'] = $e->get('accountId') === 'acc-2' ? 'New Account' : 'Old Account';
        });
        $mapper->method('delete')->willReturnCallback(static function (Entity $e) use (&$dbRow): void {
            $dbRow['deleted'] = true;
            $e->set('deleted', true);
        });

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(false);

        $em = $this->createMock(EntityManager::class);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($this->createMock(Defs::class));

        $afterSaveFetchedAccountName = null;
        $hookManager = $this->createMock(HookManager::class);
        $hookManager->method('process')->willReturnCallback(static function (string $scope, string $type, Entity $e) use (&$afterSaveFetchedAccountName): void {
            if ($type === 'afterSave') {
                $afterSaveFetchedAccountName = $e->getFetched('accountName');
            }
        });

        // Contact is scopes.Contact.object = true, while 'account' is NOT audited!
        $metadata = $this->createMock(AppMetadata::class);
        $metadata->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === ['scopes', 'Contact', 'object']) {
                return true;
            }

            return null;
        });

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('hasUser')->willReturn(false);

        $repo = new class (
            'Contact',
            $em,
            $this->createMock(EntityFactory::class),
            $metadata,
            $hookManager,
            $appState,
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            null,
        ) extends Database {};

        // MEDIUM-1: Own-table-complete Contact modifies non-audited BELONGS_TO FK with NO_STREAM + SKIP_AUDITED ->
        // Webhook still runs afterSave and MUST see pre-update fetched 'Old Account', NOT post-update 'New Account'!
        $contact = new BaseEntity('Contact', $defs, null, null, null, $loader);
        $contact->set([
            'id' => 'c-1',
            'name' => 'Jane',
            'accountId' => 'acc-1',
            'modifiedAt' => '2026-01-01 00:00:00',
            'modifiedById' => 'u1',
            'deleted' => false,
        ]);
        $contact->setAsFetched();
        $contact->setAsPartiallyLoaded();
        $contact->set('accountId', 'acc-2');

        $repo->save($contact, [SaveOption::NO_STREAM => true, SaveOption::SKIP_AUDITED => true]);

        $this->assertSame(
            'Old Account',
            $afterSaveFetchedAccountName,
            'QA 05:42 MEDIUM-1: Object-scope non-audited BELONGS_TO FK update (even with NO_STREAM/SKIP_AUDITED) must preload before UPDATE for Webhook.'
        );

        // LOW-1: Subset partial remove with SKIP_HOOKS on plain Database must execute 0 RDBLoader::load() calls!
        $loadCalls = 0;
        $dbRow['deleted'] = false;
        $subset = new BaseEntity('Contact', $defs, null, null, null, $loader);
        $subset->set(['id' => 'c-1']);
        $subset->setAsFetched();
        $subset->setAsPartiallyLoaded();

        $repo->remove($subset, [SaveOption::SKIP_HOOKS => true]);

        $this->assertSame(
            0,
            $loadCalls,
            'QA 05:42 LOW-1: Subset partial remove with SKIP_HOOKS and no afterRemove observers must execute 0 RDBLoader::load() calls.'
        );
    }

    public function testQa0803Medium1HardDeleteCascadeBelongsToPreloadsUnderSkipHooksAndStagedNonNameForeignPreloadsAndNonObjectZeroLoad(): void
    {
        // Part A (#149 MEDIUM-1): Hard-delete entity (no bool 'deleted' col) with cascadeRemoval=true BELONGS_TO <-> HAS_ONE
        // and unfetched FK removed under SKIP_HOOKS MUST still preload before delete() so cascadeRemoveRelation() finds related row!
        $hardDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'detailId' => ['type' => AttributeType::FOREIGN_ID],
            ],
            'relations' => [
                'detail' => ['type' => Entity::BELONGS_TO, 'entity' => 'HardDetail', 'key' => 'detailId'],
            ],
        ];
        $dbRow = ['id' => 'h-1', 'detailId' => 'det-99', 'deleted' => false];
        $loadCalls = 0;
        $loader = $this->createMock(Loader::class);
        $loader->method('load')->willReturnCallback(static function (Entity $e, array $clearedMap) use (&$dbRow, &$loadCalls): void {
            $loadCalls++;
            if ($dbRow['deleted']) {
                return;
            }
            foreach (['id', 'detailId'] as $attr) {
                if (!$e->hasFetched($attr)) {
                    $e->setFetched($attr, $dbRow[$attr]);
                }
                if (!$e->has($attr) && !($clearedMap[$attr] ?? false)) {
                    $e->set($attr, $dbRow[$attr]);
                }
            }
        });

        $relDefs = $this->createMock(RelationDefs::class);
        $relDefs->method('getName')->willReturn('detail');
        $relDefs->method('getType')->willReturn(RelationType::BELONGS_TO);
        $relDefs->method('tryGetForeignEntityType')->willReturn('HardDetail');
        $relDefs->method('tryGetForeignRelationName')->willReturn('parent');
        $relDefs->method('getParam')->willReturnCallback(static fn (string $p): mixed => match ($p) {
            'cascadeRemoval' => true,
            'key' => 'detailId',
            default => null,
        });
        $foreignRelDefs = $this->createMock(RelationDefs::class);
        $foreignRelDefs->method('getType')->willReturn(RelationType::HAS_ONE);

        $hardEntityDefs = $this->createMock(EntityDefs::class);
        $hardEntityDefs->method('getRelationList')->willReturn([$relDefs]);
        $foreignEntityDefs = $this->createMock(EntityDefs::class);
        $foreignEntityDefs->method('tryGetRelation')->with('parent')->willReturn($foreignRelDefs);

        $defsMock = $this->createMock(Defs::class);
        $defsMock->method('getEntity')->with('HardParent')->willReturn($hardEntityDefs);
        $defsMock->method('tryGetEntity')->willReturnCallback(static fn (string $t): ?EntityDefs => match ($t) {
            'HardParent' => $hardEntityDefs,
            'HardDetail' => $foreignEntityDefs,
            default => null,
        });

        $mapper = $this->createMock(RDBMapper::class);
        $mapper->method('delete')->willReturnCallback(static function () use (&$dbRow): void {
            $dbRow['deleted'] = true;
        });
        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(false);

        $seenDetailIdDuringCascade = null;
        $relSelectBuilder = $this->createMock(\Espo\ORM\Repository\RDBRelationSelectBuilder::class);
        $relSelectBuilder->method('sth')->willReturn($relSelectBuilder);
        $relSelectBuilder->method('find')->willReturn(new \Espo\ORM\EntityCollection([], 'HardDetail'));
        $rdbRelation = $this->createMock(\Espo\ORM\Repository\RDBRelation::class);
        $rdbRelation->method('sth')->willReturn($relSelectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($defsMock);
        $em->method('getRelation')->willReturnCallback(static function (Entity $e, string $link) use (&$seenDetailIdDuringCascade, $rdbRelation) {
            $seenDetailIdDuringCascade = $e->get('detailId');

            return $rdbRelation;
        });

        $repo = new RDBRepository('HardParent', $em, $this->createMock(OrmEntityFactory::class));

        $hard = new BaseEntity('HardParent', $hardDefs, null, null, null, $loader);
        $hard->set(['id' => 'h-1']);
        $hard->setAsFetched();
        $hard->setAsPartiallyLoaded();

        $repo->remove($hard, [SaveOption::SKIP_HOOKS => true]);

        $this->assertSame(1, $loadCalls, '#149 MEDIUM-1: Hard-delete entity with cascadeRemoval BELONGS_TO unfetched FK must preload before delete() even under SKIP_HOOKS.');
        $this->assertSame('det-99', $seenDetailIdDuringCascade);

        // Part B (71031907 LOW): Staged BELONGS_TO with accountId & accountName fetched, but non-Name Entity::FOREIGN
        // 'accountCode' unfetched -> must preload before UPDATE!
        $stagedDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'accountName' => ['type' => AttributeType::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                'accountCode' => ['type' => AttributeType::FOREIGN, 'relation' => 'account', 'foreign' => 'code'],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId'],
            ],
        ];
        $accRelDefs = $this->createMock(RelationDefs::class);
        $accRelDefs->method('getType')->willReturn(RelationType::BELONGS_TO);
        $accRelDefs->method('getParam')->willReturn('name');
        $stagedEntityDefs = $this->createMock(EntityDefs::class);
        $stagedEntityDefs->method('tryGetRelation')->willReturn($accRelDefs);
        $stagedEntityDefs->method('getRelation')->willReturn($accRelDefs);
        $stagedDefsMock = $this->createMock(Defs::class);
        $stagedDefsMock->method('tryGetEntity')->willReturn($stagedEntityDefs);
        $stagedDefsMock->method('getEntity')->willReturn($stagedEntityDefs);

        $stagedLoadCalls = 0;
        $stagedLoader = $this->createMock(Loader::class);
        $stagedLoader->method('load')->willReturnCallback(static function (Entity $e) use (&$stagedLoadCalls): void {
            $stagedLoadCalls++;
            $e->setFetched('accountCode', 'OLD-CODE');
        });
        $stagedEm = $this->createMock(EntityManager::class);
        $stagedEm->method('getDefs')->willReturn($stagedDefsMock);
        $stagedEm->method('getMapper')->willReturn($this->createMock(RDBMapper::class));
        $stagedEm->method('getTransactionManager')->willReturn($tm);

        $relations = new RDBRelations($stagedEm);
        $relationsMap = $this->createMock(RelationsMap::class);
        $relationsMap->method('get')->willReturn($relations);

        $eStaged = new BaseEntity('CustomItem', $stagedDefs, $stagedEm, null, $relations, $stagedLoader);
        $relations->setEntity($eStaged);
        $eStaged->set(['id' => 'ci-1', 'accountId' => 'a-1', 'accountName' => 'Old Acc']);
        $eStaged->setAsFetched();
        $eStaged->setAsPartiallyLoaded();

        $newAcc = new BaseEntity('Account', ['attributes' => ['id' => ['type' => AttributeType::ID], 'name' => ['type' => AttributeType::VARCHAR]]]);
        $newAcc->set(['id' => 'a-2', 'name' => 'New Acc']);
        $relations->set('account', $newAcc);

        $plainRepo = new RDBRepository('CustomItem', $stagedEm, $this->createMock(OrmEntityFactory::class), null, $relationsMap);
        $rmShould = new ReflectionMethod(RDBRepository::class, 'shouldEnsureFullyLoadedBeforeUpdate');
        $this->assertTrue(
            $rmShould->invoke($plainRepo, $eStaged, []),
            '71031907 LOW: Staged BELONGS_TO with unfetched non-Name Entity::FOREIGN (accountCode) must trigger pre-update load.'
        );

        // Part C (#149 LOW negative control): Non-object scope Database entity changing non-audited BELONGS_TO FK
        // with NO_STREAM -> 0 RDBLoader::load() calls!
        $nonObjMeta = $this->createMock(AppMetadata::class);
        $nonObjMeta->method('get')->willReturn(null);
        $nonObjRepo = new class (
            'Pipeline',
            $stagedEm,
            $this->createMock(EntityFactory::class),
            $nonObjMeta,
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            null,
        ) extends Database {};
        $nonObjEntity = new BaseEntity('Pipeline', $stagedDefs, null, null, null, $stagedLoader);
        $nonObjEntity->set(['id' => 'p-1', 'accountId' => 'a-1']);
        $nonObjEntity->setAsFetched();
        $nonObjEntity->setAsPartiallyLoaded();
        $nonObjEntity->set('accountId', 'a-2');

        $rmDbShould = new ReflectionMethod(Database::class, 'shouldEnsureFullyLoadedBeforeUpdate');
        $this->assertFalse(
            $rmDbShould->invoke($nonObjRepo, $nonObjEntity, [SaveOption::NO_STREAM => true]),
            '#149 LOW negative control: Non-object scope with changed non-audited BELONGS_TO FK under NO_STREAM must NOT force RDBLoader::load().'
        );
    }
}
