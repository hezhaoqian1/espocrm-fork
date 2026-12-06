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
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityFactory;
use Espo\Core\ORM\EntityManager;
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
use Espo\ORM\Defs;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory as OrmEntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\Query\Update;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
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
}
