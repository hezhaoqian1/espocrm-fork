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

namespace tests\unit\Espo\Core\Select\Where;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Select\AccessControl\Applier as AccessControlApplier;
use Espo\Core\Select\AccessControl\Filter as AccessControlFilter;
use Espo\Core\Select\AccessControl\FilterFactory as AccessControlFilterFactory;
use Espo\Core\Select\Helpers\RandomStringGenerator;
use Espo\Core\Select\Where\Applier as WhereApplier;
use Espo\Core\Select\Where\Checker;
use Espo\Core\Select\Where\CheckerFactory;
use Espo\Core\Select\Where\Converter;
use Espo\Core\Select\Where\Converter\Params as ConverterParams;
use Espo\Core\Select\Where\ConverterFactory;
use Espo\Core\Select\Where\DefaultDateTimeItemTransformer;
use Espo\Core\Select\Where\ForeignAccessControlProvider;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Select\Where\ItemConverterFactory;
use Espo\Core\Select\Where\ItemConverters\InCategory;
use Espo\Core\Select\Where\ItemGeneralConverter;
use Espo\Core\Select\Where\Params as WhereParams;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs as ORMDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use PDO;
use PHPUnit\Framework\TestCase;

class Wave227Bug45ForeignRecordAclTest extends TestCase
{
    private function createOrmMetadata(): OrmMetadata
    {
        $raw = [
            'Contact' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'lastName' => ['type' => Entity::VARCHAR],
                    'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'accountName' => [
                        'type' => Entity::FOREIGN,
                        'relation' => 'account',
                        'foreign' => 'name',
                    ],
                    'accountTags' => [
                        'type' => Entity::FOREIGN,
                        'relation' => 'account',
                        'foreign' => 'tags',
                    ],
                    'folderId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [
                    'account' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Account',
                        'key' => 'accountId',
                        'foreignKey' => 'id',
                        'foreign' => 'contacts',
                    ],
                    'accounts' => [
                        'type' => Entity::MANY_MANY,
                        'entity' => 'Account',
                        'relationName' => 'accountContact',
                        'midKeys' => ['contactId', 'accountId'],
                        'foreignKey' => 'id',
                        'key' => 'id',
                        'foreign' => 'contacts',
                    ],
                    'folder' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'DocumentFolder',
                        'key' => 'folderId',
                        'foreignKey' => 'id',
                    ],
                    'categories' => [
                        'type' => Entity::MANY_MANY,
                        'entity' => 'DocumentFolder',
                        'relationName' => 'contactDocumentFolder',
                        'midKeys' => ['contactId', 'documentFolderId'],
                        'foreignKey' => 'id',
                        'key' => 'id',
                    ],
                    'parent' => [
                        'type' => Entity::BELONGS_TO_PARENT,
                        'key' => 'parentId',
                        'typeKey' => 'parentType',
                    ],
                ],
            ],
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'name' => ['type' => Entity::VARCHAR],
                    'industry' => ['type' => Entity::VARCHAR],
                    'tags' => ['type' => Entity::JSON_ARRAY, 'storeArrayValues' => true],
                    'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [
                    'opportunities' => [
                        'type' => Entity::HAS_MANY,
                        'entity' => 'Opportunity',
                        'key' => 'id',
                        'foreignKey' => 'accountId',
                        'foreign' => 'account',
                    ],
                    'contacts' => [
                        'type' => Entity::MANY_MANY,
                        'entity' => 'Contact',
                        'relationName' => 'accountContact',
                        'midKeys' => ['accountId', 'contactId'],
                        'foreignKey' => 'id',
                        'key' => 'id',
                        'foreign' => 'accounts',
                    ],
                    'primaryNote' => [
                        'type' => Entity::HAS_ONE,
                        'entity' => 'Note',
                        'key' => 'id',
                        'foreignKey' => 'accountId',
                    ],
                    'tasks' => [
                        'type' => Entity::HAS_CHILDREN,
                        'entity' => 'Task',
                        'key' => 'id',
                        'foreignKey' => 'parentId',
                        'foreignType' => 'parentType',
                    ],
                ],
            ],
            'Opportunity' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'stage' => ['type' => Entity::VARCHAR],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [
                    'account' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'Account',
                        'key' => 'accountId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
            'Note' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'Task' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::VARCHAR],
                ],
                'relations' => [],
            ],
            'AccountContact' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'accountId' => ['type' => Entity::FOREIGN_ID],
                    'contactId' => ['type' => Entity::FOREIGN_ID],
                    'role' => ['type' => Entity::VARCHAR],
                ],
                'relations' => [],
            ],
            'ArrayValue' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'entityId' => ['type' => Entity::FOREIGN_ID],
                    'entityType' => ['type' => Entity::VARCHAR],
                    'attribute' => ['type' => Entity::VARCHAR],
                    'value' => ['type' => Entity::VARCHAR],
                ],
                'relations' => [],
            ],
            'DocumentFolder' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'name' => ['type' => Entity::VARCHAR],
                    'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'DocumentFolderPath' => [
                'attributes' => [
                    'ascendorId' => ['type' => Entity::FOREIGN_ID],
                    'descendorId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'ContactDocumentFolder' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'contactId' => ['type' => Entity::FOREIGN_ID],
                    'documentFolderId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'User' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'type' => ['type' => Entity::VARCHAR],
                    'isActive' => ['type' => Entity::BOOL],
                ],
                'relations' => [],
            ],
        ];

        foreach ($raw as $entityName => $entityData) {
            $raw[$entityName]['fields'] = $entityData['attributes'];
        }

        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($raw);

        return new OrmMetadata($provider);
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer, ORMDefs, EntityManager}
     */
    private function createComposersAndOrm(): array
    {
        $ormMetadata = $this->createOrmMetadata();
        $ormDefs = $ormMetadata->getDefs();

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'"
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (string $entityType): Entity => new BaseEntity(
                $entityType,
                $ormMetadata->get($entityType) ?? []
            )
        );

        $mysql = new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata);
        $pgsql = new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata);

        $em = $this->createMock(EntityManager::class);
        $em->method('getMetadata')->willReturn($ormMetadata);
        $em->method('getDefs')->willReturn($ormDefs);
        $em->method('getNewEntity')->willReturnCallback(
            static fn (string $entityType): Entity => $entityFactory->create($entityType)
        );

        return [$mysql, $pgsql, $ormDefs, $em];
    }

    private function createMockUser(
        string $id = 'user-1',
        bool $isSystem = false,
        bool $isPortal = false,
        bool $isFetched = true,
        bool $hasId = true,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isSystem')->willReturn($isSystem);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isFetched')->willReturn($isFetched);
        $user->method('hasId')->willReturn($hasId);

        return $user;
    }

    public function testBaseQueryComposerAppliesBelongsToJoinConditionsOnMysqlAndPostgresql(): void
    {
        [$mysql, $pgsql] = $this->createComposersAndOrm();

        $allowedAccountSq = SelectBuilder::create()
            ->from('Account')
            ->select(['id'])
            ->where(['assignedUserId' => 'user-1'])
            ->build();

        $queryWithSubQuery = SelectBuilder::create()
            ->from('Contact')
            ->select(['id'])
            ->leftJoin('account', null, ['id=s' => $allowedAccountSq])
            ->where(['account.name=' => 'Secret'])
            ->build();

        $mysqlSql = $mysql->composeSelect($queryWithSubQuery);
        $pgsqlSql = $pgsql->composeSelect($queryWithSubQuery);

        $this->assertStringContainsString(
            "LEFT JOIN `account` AS `account` ON contact.account_id = account.id AND account.deleted = 0 AND account.id IN (SELECT account.id AS `id` FROM `account` WHERE account.assigned_user_id = 'user-1' AND account.deleted = 0)",
            $mysqlSql,
            'BUG-45: MysqlQueryComposer must compile BELONGS_TO join $conditions (id=s subquery) into ON clause.'
        );
        $this->assertStringContainsString(
            'LEFT JOIN "account" AS "account" ON "contact"."account_id" = "account"."id" AND "account"."deleted" = false AND "account"."id" IN (SELECT "account"."id" AS "id" FROM "account" WHERE "account"."assigned_user_id" = \'user-1\' AND "account"."deleted" = false)',
            $pgsqlSql,
            'BUG-45: PostgresqlQueryComposer must compile BELONGS_TO join $conditions (id=s subquery) into ON clause.'
        );

        $queryFailClosed = SelectBuilder::create()
            ->from('Contact')
            ->select(['id'])
            ->leftJoin('account', null, ['id=' => []])
            ->where(['account.name!=' => 'Public'])
            ->build();

        $this->assertStringContainsString(
            'ON contact.account_id = account.id AND account.deleted = 0 AND 0',
            $mysql->composeSelect($queryFailClosed),
            'BUG-45: MysqlQueryComposer must compile fail-closed BELONGS_TO join condition id=[] as AND 0.'
        );
        $this->assertStringContainsString(
            'ON "contact"."account_id" = "account"."id" AND "account"."deleted" = false AND false',
            $pgsql->composeSelect($queryFailClosed),
            'BUG-45: PostgresqlQueryComposer must compile fail-closed BELONGS_TO join condition id=[] as AND false.'
        );

        // Auto-join BC: regular SELECT * without explicit join conditions must remain unaffected.
        $autoJoinQuery = SelectBuilder::create()
            ->from('Contact')
            ->select(['id', 'accountName'])
            ->build();

        $this->assertStringContainsString(
            'LEFT JOIN `account` AS `account` ON contact.account_id = account.id AND account.deleted = 0',
            $mysql->composeSelect($autoJoinQuery)
        );
        $this->assertStringNotContainsString('IN (SELECT', $mysql->composeSelect($autoJoinQuery));
    }

    public function testForeignAccessControlProviderEnforcesScopeLevelPortalCustomAndFailClosed(): void
    {
        $this->assertTrue(
            class_exists(ForeignAccessControlProvider::class),
            'BUG-45: ForeignAccessControlProvider must exist to build foreign record-level ACL subqueries.'
        );

        [$mysql, $pgsql, $ormDefs] = $this->createComposersAndOrm();

        $metadataMap = [
            'scopes.Account.acl' => true,
            'scopes.Opportunity.acl' => true,
            'scopes.Contact.acl' => true,
            'scopes.Note.acl' => true,
            'scopes.Task.acl' => true,
            'scopes.EmailAddress.acl' => false,
            'scopes.User.acl' => true,
            'selectDefs.User.accessControlFilterClassNameMap' => [
                'mandatory' => 'Espo\\Classes\\Select\\User\\AccessControlFilters\\Mandatory',
            ],
            'scopes.EmailFolder.acl' => null,
            'selectDefs.EmailFolder.accessControlFilterClassNameMap' => [
                'mandatory' => 'Espo\\Classes\\Select\\EmailFolder\\AccessControlFilters\\Mandatory',
            ],
            'scopes.Account.aclPortal' => true,
        ];

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array $path) use (&$metadataMap): mixed {
                return $metadataMap[implode('.', $path)] ?? null;
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static function (string $scope, ?string $action): bool {
                if ($scope === 'ForbiddenScope') {
                    return false;
                }
                if ($scope === 'NotImplScope') {
                    throw new NotImplemented();
                }

                return true;
            }
        );
        $acl->method('getLevel')->willReturnCallback(
            static function (string $scope, string $action): string {
                return match ($scope) {
                    'Account' => Table::LEVEL_OWN,
                    'Opportunity' => Table::LEVEL_OWN,
                    'Contact' => Table::LEVEL_OWN,
                    'Note' => Table::LEVEL_ALL,
                    'Task' => Table::LEVEL_NO,
                    'User' => Table::LEVEL_ALL,
                    'EmailFolder' => Table::LEVEL_YES,
                    default => Table::LEVEL_ALL,
                };
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->willReturn($acl);

        $userAclProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclProvider->method('get')->willReturnCallback(
            static function (User $u) use ($aclManager): AclManager {
                if ($u->getId() === 'no-acl-user') {
                    throw new NotAvailable();
                }

                return $aclManager;
            }
        );

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $applierEntityTypeParam = (new \ReflectionClass(AccessControlApplier::class))
            ->getConstructor()
            ?->getParameters()[0];

        $injectableFactory->method('createWithBinding')->willReturnCallback(
            function (string $className, $bindingContainer) use ($applierEntityTypeParam): object {
                if ($className === AccessControlApplier::class) {
                    $entityType = $applierEntityTypeParam !== null &&
                        $bindingContainer->hasByParam(new \ReflectionClass(AccessControlApplier::class), $applierEntityTypeParam)
                        ? $bindingContainer->getByParam(
                            new \ReflectionClass(AccessControlApplier::class),
                            $applierEntityTypeParam
                        )->getValue()
                        : null;

                    $applier = $this->createMock(AccessControlApplier::class);
                    $applier->method('apply')->willReturnCallback(
                        static function (SelectBuilder $qb) use ($entityType): void {
                            if ($entityType === 'Account' || $entityType === 'Opportunity' || $entityType === 'Contact') {
                                $qb->where(['assignedUserId' => 'user-1'])->order('name')->limit(0, 10);
                            } elseif ($entityType === 'User') {
                                $qb->where(['type!=' => User::TYPE_SUPER_ADMIN, 'isActive' => true]);
                            }
                        }
                    );

                    return $applier;
                }

                if ($className === AccessControlFilterFactory::class) {
                    $factory = $this->createMock(AccessControlFilterFactory::class);
                    $factory->method('has')->willReturnCallback(
                        static fn (string $e, string $name): bool => $e === 'EmailFolder' && $name === 'mandatory'
                    );
                    $factory->method('create')->willReturnCallback(
                        function (string $e, User $u, string $name): AccessControlFilter {
                            $filter = $this->createMock(AccessControlFilter::class);
                            $filter->method('apply')->willReturnCallback(
                                static function (SelectBuilder $qb) use ($u): void {
                                    $qb->where(['assignedUserId' => $u->getId()]);
                                }
                            );

                            return $filter;
                        }
                    );

                    return $factory;
                }

                throw new \RuntimeException("Unexpected createWithBinding($className)");
            }
        );

        $provider = new ForeignAccessControlProvider(
            $injectableFactory,
            $userAclProvider,
            $metadata,
            $ormDefs,
        );

        $regularUser = $this->createMockUser('user-1');
        $systemUser = $this->createMockUser('system', isSystem: true);
        $unfetchedUser = $this->createMockUser('user-2', isFetched: false);
        $noAclUser = $this->createMockUser('no-acl-user');
        $portalUserWrongManager = $this->createMockUser('portal-1', isPortal: true);

        // 1. System user fast-path -> null.
        $this->assertNull($provider->getAllowedIdSubQuery('Account', $systemUser));

        // 2. Unfetched / unavailable / scope-denied / NotImplemented / Portal wrong manager -> false (fail-closed).
        $this->assertFalse($provider->getAllowedIdSubQuery('Account', $unfetchedUser));
        $this->assertFalse($provider->getAllowedIdSubQuery('Account', $noAclUser));
        $this->assertFalse($provider->getAllowedIdSubQuery('ForbiddenScope', $regularUser));
        $this->assertFalse($provider->getAllowedIdSubQuery('NotImplScope', $regularUser));
        $this->assertFalse($provider->getAllowedIdSubQuery('Account', $portalUserWrongManager));

        // 3. Non-ACL scope (EmailAddress) and LEVEL_ALL without custom filter (Note) -> null (zero overhead).
        $this->assertNull($provider->getAllowedIdSubQuery('EmailAddress', $regularUser));
        $this->assertNull($provider->getAllowedIdSubQuery('Note', $regularUser));

        // 4. LEVEL_NO (Task) -> false (fail-closed).
        $this->assertFalse($provider->getAllowedIdSubQuery('Task', $regularUser));

        // 5. LEVEL_OWN (Account) -> Select with ORDER/LIMIT stripped.
        $accountSq = $provider->getAllowedIdSubQuery('Account', $regularUser);
        $this->assertInstanceOf(Select::class, $accountSq);
        $this->assertSame(['id'], $accountSq->getRaw()['select']);
        $this->assertSame([], $accountSq->getOrder());
        $this->assertNull($accountSq->getLimit());
        $this->assertNull($accountSq->getOffset());

        // 6. User with LEVEL_ALL still applies custom Mandatory filter (blocking super-admin/inactive)
        //    while preserving non-secret built-in type=system actor for internal users (both dialects).
        $userSq = $provider->getAllowedIdSubQuery('User', $regularUser);
        $this->assertInstanceOf(Select::class, $userSq);
        $userMysqlSql = $mysql->composeSelect($userSq);
        $userPgsqlSql = $pgsql->composeSelect($userSq);
        $this->assertStringContainsString("user.type <> 'super-admin'", $userMysqlSql);
        $this->assertStringContainsString("OR (user.type = 'system')) AND user.deleted = 0", $userMysqlSql);
        $this->assertStringContainsString('"user"."type" <> \'super-admin\'', $userPgsqlSql);
        $this->assertStringContainsString('OR ("user"."type" = \'system\')) AND "user"."deleted" = false', $userPgsqlSql);

        // 7. EmailFolder (LEVEL_YES boolean + custom mandatory) applies mandatory without falling into DefaultFilterResolver 'no'.
        $folderSq = $provider->getAllowedIdSubQuery('EmailFolder', $regularUser);
        $this->assertInstanceOf(Select::class, $folderSq);
        $this->assertSame(['assignedUserId' => 'user-1'], $folderSq->getWhere()->getRaw());

        // 8. Join condition columns per relation type:
        // BELONGS_TO -> id=s on foreign table
        $belongsToCond = $provider->getJoinConditions('Contact', 'account', $regularUser);
        $this->assertIsArray($belongsToCond);
        $this->assertArrayHasKey('id=s', $belongsToCond);

        // HAS_MANY -> id=s on foreign table (NOT foreignKey 'accountId'!)
        $hasManyCond = $provider->getJoinConditions('Account', 'opportunities', $regularUser);
        $this->assertIsArray($hasManyCond);
        $this->assertArrayHasKey('id=s', $hasManyCond);
        $this->assertArrayNotHasKey('accountId=s', $hasManyCond);

        // MANY_MANY -> foreignMidKey=s on middle table ('contactId=s')
        $manyManyCond = $provider->getJoinConditions('Account', 'contacts', $regularUser);
        $this->assertIsArray($manyManyCond);
        $this->assertArrayHasKey('contactId=s', $manyManyCond);
        $this->assertArrayNotHasKey('id=s', $manyManyCond);

        // HAS_CHILDREN (Task LEVEL_NO) -> fail-closed ['id=' => []]
        $this->assertSame(['id=' => []], $provider->getJoinConditions('Account', 'tasks', $regularUser));

        // BELONGS_TO_PARENT -> fail-closed ['id=' => []]
        $this->assertSame(['id=' => []], $provider->getJoinConditions('Contact', 'parent', $regularUser));

        // 9. Re-entrancy guard fails closed without infinite recursion.
        $reentrantUser = $this->createMockUser('reentrant-1');
        $metadataMap['scopes.CycleEntity.acl'] = true;
        $reentrantFactory = $this->createMock(InjectableFactory::class);
        $cycleProvider = new ForeignAccessControlProvider(
            $reentrantFactory,
            $userAclProvider,
            $metadata,
            $ormDefs,
        );
        $nestedResult = 'not-called';
        $reentrantFactory->method('createWithBinding')->willReturnCallback(
            function () use ($cycleProvider, $reentrantUser, &$nestedResult): object {
                $applier = $this->createMock(AccessControlApplier::class);
                $applier->method('apply')->willReturnCallback(
                    static function (SelectBuilder $qb) use ($cycleProvider, $reentrantUser, &$nestedResult): void {
                        $nestedResult = $cycleProvider->getAllowedIdSubQuery('CycleEntity', $reentrantUser);
                        if ($nestedResult === false) {
                            $qb->where(['id=' => []]);
                        }
                    }
                );

                return $applier;
            }
        );
        $cycleResult = $cycleProvider->getAllowedIdSubQuery('CycleEntity', $reentrantUser);
        $this->assertFalse($nestedResult, 'Re-entrant getAllowedIdSubQuery() must fail closed with false.');
        $this->assertInstanceOf(Select::class, $cycleResult);
    }

    public function testWhereApplierAndConverterEnforceForeignAclAcrossDottedForeignSubqueryAndAliasCollision(): void
    {
        [$mysql, $pgsql, $ormDefs, $em] = $this->createComposersAndOrm();

        $allowedAccountSq = SelectBuilder::create()
            ->from('Account')
            ->select(['id'])
            ->where(['assignedUserId' => 'user-1'])
            ->build();
        $allowedOppSq = SelectBuilder::create()
            ->from('Opportunity')
            ->select(['id'])
            ->where(['assignedUserId' => 'user-1'])
            ->build();
        $allowedContactSq = SelectBuilder::create()
            ->from('Contact')
            ->select(['id'])
            ->where(['assignedUserId' => 'user-1'])
            ->build();

        $provider = null;
        if (class_exists(ForeignAccessControlProvider::class)) {
            $provider = $this->createMock(ForeignAccessControlProvider::class);
            $provider->method('getJoinConditions')->willReturnCallback(
                static function (string $entityType, string $link) use ($allowedAccountSq, $allowedOppSq, $allowedContactSq): ?array {
                    return match ("$entityType.$link") {
                        'Contact.account' => ['id=s' => $allowedAccountSq],
                        'Account.opportunities' => ['id=s' => $allowedOppSq],
                        'Account.contacts' => ['contactId=s' => $allowedContactSq],
                        default => null,
                    };
                }
            );
            $provider->method('getAllowedIdSubQuery')->willReturnCallback(
                static fn (string $foreignEntityType): Select|false|null => match ($foreignEntityType) {
                    'Account' => $allowedAccountSq,
                    'Opportunity' => $allowedOppSq,
                    'Contact' => $allowedContactSq,
                    default => null,
                }
            );
        }

        $user = $this->createMockUser('user-1');
        $scanner = new Scanner($em);
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(Config\ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $metadata = $this->createMock(Metadata::class);
        $itemConverterFactory = $this->createMock(ItemConverterFactory::class);
        $randomGen = $this->createMock(RandomStringGenerator::class);
        $randomGen->method('generate')->willReturn('Rnd');

        $dateTimeTransformer = new DefaultDateTimeItemTransformer($config, $appConfig);
        $itemGeneralConverter = $provider !== null
            ? new ItemGeneralConverter(
                'Contact',
                $user,
                $dateTimeTransformer,
                $scanner,
                $itemConverterFactory,
                $randomGen,
                $ormDefs,
                $config,
                $metadata,
                $appConfig,
                $provider,
            )
            : new ItemGeneralConverter(
                'Contact',
                $user,
                $dateTimeTransformer,
                $scanner,
                $itemConverterFactory,
                $randomGen,
                $ormDefs,
                $config,
                $metadata,
                $appConfig,
            );

        $converter = $provider !== null
            ? new Converter($itemGeneralConverter, $scanner, $user, $provider)
            : new Converter($itemGeneralConverter, $scanner);

        $checker = $this->createMock(Checker::class);
        $checkerFactory = $this->createMock(CheckerFactory::class);
        $checkerFactory->method('create')->willReturn($checker);
        $converterFactory = $this->createMock(ConverterFactory::class);
        $converterFactory->method('create')->willReturn($converter);

        $applier = new WhereApplier('Contact', $user, $converterFactory, $checkerFactory);

        // 1. Dotted BELONGS_TO with duplicate references (account.name AND account.industry) -> single ACL-constrained LEFT JOIN.
        $qb1 = SelectBuilder::create()->from('Contact')->select(['id']);
        $applier->apply(
            $qb1,
            Item::fromRaw([
                'type' => Type::AND,
                'value' => [
                    ['type' => Type::EQUALS, 'attribute' => 'account.name', 'value' => 'Secret'],
                    ['type' => Type::EQUALS, 'attribute' => 'account.industry', 'value' => 'Finance'],
                ],
            ]),
            WhereParams::fromAssoc(['applyPermissionCheck' => true])
        );
        $sql1 = $mysql->composeSelect($qb1->build());
        $this->assertSame(
            1,
            substr_count($sql1, 'LEFT JOIN `account` AS `account`'),
            'Duplicate dotted link references in one WhereItem must produce exactly one LEFT JOIN.'
        );
        $this->assertStringContainsString(
            "account.id IN (SELECT account.id AS `id` FROM `account` WHERE account.assigned_user_id = 'user-1'",
            $sql1,
            'BUG-45: WhereApplier with applyPermissionCheck=true must attach foreign record ACL to dotted BELONGS_TO LEFT JOIN.'
        );

        // 2. AttributeType::FOREIGN (accountName) -> ACL-constrained LEFT JOIN.
        $qb2 = SelectBuilder::create()->from('Contact')->select(['id']);
        $applier->apply(
            $qb2,
            Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'accountName', 'value' => 'Secret']),
            WhereParams::fromAssoc(['applyPermissionCheck' => true])
        );
        $this->assertStringContainsString(
            "account.id IN (SELECT account.id AS `id` FROM `account` WHERE account.assigned_user_id = 'user-1'",
            $mysql->composeSelect($qb2->build()),
            'BUG-45: AttributeType::FOREIGN (accountName) must attach foreign record ACL to LEFT JOIN.'
        );

        // 3. Pre-existing outer join alias collision (e.g. OrderApplier joined `account` first) -> convertSubQuery isolation.
        $qb3 = SelectBuilder::create()->from('Contact')->select(['id'])->leftJoin('account');
        $applier->apply(
            $qb3,
            Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'account.name', 'value' => 'Secret']),
            WhereParams::fromAssoc(['applyPermissionCheck' => true])
        );
        $sql3 = $mysql->composeSelect($qb3->build());
        $this->assertStringContainsString(
            'contact.id IN (SELECT contact.id AS `id` FROM `contact` LEFT JOIN `account` AS `account` ON contact.account_id = account.id AND account.deleted = 0 AND account.id IN (SELECT account.id',
            $sql3,
            'BUG-45: Pre-existing outer join alias must trigger isolated convertSubQuery() with foreign ACL.'
        );

        // 4. HAS_MANY + MANY_MANY via convertSubQuery must propagate applyAccessControl into the subquery!
        $accountItemGeneral = $provider !== null
            ? new ItemGeneralConverter(
                'Account',
                $user,
                $dateTimeTransformer,
                $scanner,
                $itemConverterFactory,
                $randomGen,
                $ormDefs,
                $config,
                $metadata,
                $appConfig,
                $provider,
            )
            : new ItemGeneralConverter(
                'Account',
                $user,
                $dateTimeTransformer,
                $scanner,
                $itemConverterFactory,
                $randomGen,
                $ormDefs,
                $config,
                $metadata,
                $appConfig,
            );
        $accountConverter = $provider !== null
            ? new Converter($accountItemGeneral, $scanner, $user, $provider)
            : new Converter($accountItemGeneral, $scanner);

        $accountConverterFactory = $this->createMock(ConverterFactory::class);
        $accountConverterFactory->method('create')->willReturn($accountConverter);
        $accountApplier = new WhereApplier('Account', $user, $accountConverterFactory, $checkerFactory);

        $qbHasMany = SelectBuilder::create()->from('Account')->select(['id']);
        $accountApplier->apply(
            $qbHasMany,
            Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'opportunities.stage', 'value' => 'Closed Won']),
            WhereParams::fromAssoc(['applyPermissionCheck' => true])
        );
        $this->assertStringContainsString(
            "opportunities.id IN (SELECT opportunity.id AS `id` FROM `opportunity` WHERE opportunity.assigned_user_id = 'user-1'",
            $mysql->composeSelect($qbHasMany->build()),
            'BUG-45: HAS_MANY convertSubQuery() must propagate applyAccessControl and filter opportunities.id.'
        );

        $qbManyMany = SelectBuilder::create()->from('Account')->select(['id']);
        $accountApplier->apply(
            $qbManyMany,
            Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'contacts.lastName', 'value' => 'Doe']),
            WhereParams::fromAssoc(['applyPermissionCheck' => true])
        );
        $sqlManyManyMysql = $mysql->composeSelect($qbManyMany->build());
        $sqlManyManyPgsql = $pgsql->composeSelect($qbManyMany->build());
        $this->assertStringContainsString(
            "contactsMiddle.contact_id IN (SELECT contact.id AS `id` FROM `contact` WHERE contact.assigned_user_id = 'user-1'",
            $sqlManyManyMysql,
            'BUG-45: MANY_MANY convertSubQuery() must constrain contactsMiddle.contact_id on MariaDB.'
        );
        $this->assertStringContainsString(
            '"contactsMiddle"."contact_id" IN (SELECT "contact"."id" AS "id" FROM "contact" WHERE "contact"."assigned_user_id" = \'user-1\'',
            $sqlManyManyPgsql,
            'BUG-45: MANY_MANY convertSubQuery() must constrain contactsMiddle.contact_id on PostgreSQL.'
        );

        // 5. BC: applyPermissionCheck=false must NOT attach foreign ACL conditions.
        $qbNoAcl = SelectBuilder::create()->from('Contact')->select(['id']);
        $applier->apply(
            $qbNoAcl,
            Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'account.name', 'value' => 'Public']),
            WhereParams::fromAssoc(['applyPermissionCheck' => false])
        );
        $this->assertStringNotContainsString(
            'assigned_user_id',
            $mysql->composeSelect($qbNoAcl->build())
        );
    }

    public function testItemGeneralConverterEnforcesForeignAclOnNotSubqueryColumnArrayAndIsLinked(): void
    {
        [$mysql, $pgsql, $ormDefs, $em] = $this->createComposersAndOrm();

        $allowedAccountSq = SelectBuilder::create()
            ->from('Account')
            ->select(['id'])
            ->where(['assignedUserId' => 'user-1'])
            ->build();
        $allowedContactSq = SelectBuilder::create()
            ->from('Contact')
            ->select(['id'])
            ->where(['assignedUserId' => 'user-1'])
            ->build();

        $provider = null;
        if (class_exists(ForeignAccessControlProvider::class)) {
            $provider = $this->createMock(ForeignAccessControlProvider::class);
            $provider->method('getJoinConditions')->willReturnCallback(
                static function (string $entityType, string $link) use ($allowedAccountSq, $allowedContactSq): ?array {
                    return match ("$entityType.$link") {
                        'Contact.account' => ['id=s' => $allowedAccountSq],
                        'Account.contacts' => ['contactId=s' => $allowedContactSq],
                        default => null,
                    };
                }
            );
            $provider->method('getAllowedIdSubQuery')->willReturnCallback(
                static fn (string $foreignEntityType): Select|false|null => match ($foreignEntityType) {
                    'Account' => $allowedAccountSq,
                    'Contact' => $allowedContactSq,
                    default => null,
                }
            );
        }

        $user = $this->createMockUser('user-1');
        $scanner = new Scanner($em);
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(Config\ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array $path): mixed {
                return match (implode('.', $path)) {
                    'entityDefs.Account.fields.contactRole.link' => 'contacts',
                    'entityDefs.Account.fields.contactRole.column' => 'role',
                    default => null,
                };
            }
        );
        $itemConverterFactory = $this->createMock(ItemConverterFactory::class);
        $randomGen = $this->createMock(RandomStringGenerator::class);
        $randomGen->method('generate')->willReturn('Rnd');
        $dateTimeTransformer = new DefaultDateTimeItemTransformer($config, $appConfig);

        $buildConverter = static function (string $entityType) use (
            $user,
            $dateTimeTransformer,
            $scanner,
            $itemConverterFactory,
            $randomGen,
            $ormDefs,
            $config,
            $metadata,
            $appConfig,
            $provider,
        ): Converter {
            $itemGeneral = $provider !== null
                ? new ItemGeneralConverter(
                    $entityType,
                    $user,
                    $dateTimeTransformer,
                    $scanner,
                    $itemConverterFactory,
                    $randomGen,
                    $ormDefs,
                    $config,
                    $metadata,
                    $appConfig,
                    $provider,
                )
                : new ItemGeneralConverter(
                    $entityType,
                    $user,
                    $dateTimeTransformer,
                    $scanner,
                    $itemConverterFactory,
                    $randomGen,
                    $ormDefs,
                    $config,
                    $metadata,
                    $appConfig,
                );

            return $provider !== null
                ? new Converter($itemGeneral, $scanner, $user, $provider)
                : new Converter($itemGeneral, $scanner);
        };

        $contactConverter = $buildConverter('Contact');
        $accountConverter = $buildConverter('Account');

        $params = new ConverterParams(useSubQueryIfMany: true);
        if (method_exists($params, 'applyAccessControl')) {
            $params = new ConverterParams(useSubQueryIfMany: true, applyAccessControl: true);
        }

        // 1. Nested NOT / SUBQUERY_NOT_IN with dotted account.name
        $qbNot = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbNot->where(
            $contactConverter->convert(
                $qbNot,
                Item::fromRaw([
                    'type' => Type::NOT,
                    'value' => [
                        ['type' => Type::EQUALS, 'attribute' => 'account.name', 'value' => 'Secret'],
                    ],
                ]),
                $params
            )
        );
        $this->assertStringContainsString(
            "account.id IN (SELECT account.id AS `id` FROM `account` WHERE account.assigned_user_id = 'user-1'",
            $mysql->composeSelect($qbNot->build()),
            'BUG-45: Nested NOT subquery must enforce foreign record ACL on joined account.'
        );

        // 2. columnEquals on MANY_MANY middle column (Account.contactRole -> contactsMiddle.role)
        $qbCol = SelectBuilder::create()->from('Account')->select(['id']);
        $qbCol->where(
            $accountConverter->convert(
                $qbCol,
                Item::fromRaw([
                    'type' => 'columnEquals',
                    'attribute' => 'contactRole',
                    'value' => 'CEO',
                ]),
                $params
            )
        );
        $this->assertStringContainsString(
            "contactsMiddle.contact_id IN (SELECT contact.id AS `id` FROM `contact` WHERE contact.assigned_user_id = 'user-1'",
            $mysql->composeSelect($qbCol->build()),
            'BUG-45: columnEquals must enforce foreign record ACL on MANY_MANY middle join.'
        );

        // 3. Foreign ARRAY_ANY_OF & ARRAY_NONE_OF on account.tags
        $qbArr = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbArr->where(
            $contactConverter->convert(
                $qbArr,
                Item::fromRaw([
                    'type' => Type::ARRAY_NONE_OF,
                    'attribute' => 'account.tags',
                    'value' => ['vip'],
                ]),
                $params
            )
        );
        $this->assertStringContainsString(
            "accountArrayFilterRnd.id IN (SELECT account.id AS `id` FROM `account` WHERE account.assigned_user_id = 'user-1'",
            $mysql->composeSelect($qbArr->build()),
            'BUG-45: Foreign ARRAY_NONE_OF must attach foreign record ACL to accountArrayFilter join.'
        );

        // 4. isLinked / isNotLinked on MANY_MANY (Account.contacts) & BELONGS_TO (Contact.account)
        $qbIsLinkedMany = SelectBuilder::create()->from('Account')->select(['id']);
        $qbIsLinkedMany->where(
            $accountConverter->convert(
                $qbIsLinkedMany,
                Item::fromRaw(['type' => Type::IS_LINKED_WITH_ANY, 'attribute' => 'contacts']),
                $params
            )
        );
        $this->assertStringContainsString(
            "contactsIsLinkedFilterRnd.contact_id IN (SELECT contact.id AS `id` FROM `contact` WHERE contact.assigned_user_id = 'user-1'",
            $mysql->composeSelect($qbIsLinkedMany->build()),
            'BUG-45: isLinked (MANY_MANY) must constrain middle-table foreign key with foreign record ACL.'
        );
        $this->assertStringContainsString(
            '"contactsIsLinkedFilterRnd"."contact_id" IN (SELECT "contact"."id" AS "id" FROM "contact" WHERE "contact"."assigned_user_id" = \'user-1\'',
            $pgsql->composeSelect($qbIsLinkedMany->build()),
            'BUG-45: isLinked (MANY_MANY) must compose valid PostgreSQL SQL.'
        );

        $qbIsNotLinkedBelongsTo = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbIsNotLinkedBelongsTo->where(
            $contactConverter->convert(
                $qbIsNotLinkedBelongsTo,
                Item::fromRaw(['type' => Type::IS_LINKED_WITH_NONE, 'attribute' => 'account']),
                $params
            )
        );
        $this->assertStringContainsString(
            "accountIsLinkedFilterRnd.id IN (SELECT account.id AS `id` FROM `account` WHERE account.assigned_user_id = 'user-1'",
            $mysql->composeSelect($qbIsNotLinkedBelongsTo->build()),
            'BUG-45: isNotLinked (BELONGS_TO) must constrain foreign join with foreign record ACL so unreadable rows behave like unlinked.'
        );
    }

    public function testInCategoryEnforcesForeignAclOnDescendantCategoriesForBelongsToAndManyMany(): void
    {
        [$mysql, $pgsql, $ormDefs] = $this->createComposersAndOrm();

        $allowedFolderSq = SelectBuilder::create()
            ->from('DocumentFolder')
            ->select(['id'])
            ->where(['assignedUserId' => 'user-1'])
            ->build();

        $user = $this->createMockUser('user-1');

        $provider = null;
        if (class_exists(ForeignAccessControlProvider::class)) {
            $provider = $this->createMock(ForeignAccessControlProvider::class);
            $provider->method('getAllowedIdSubQuery')->willReturnCallback(
                static fn (string $foreignEntityType): Select|false|null => $foreignEntityType === 'DocumentFolder'
                    ? $allowedFolderSq
                    : null
            );
        }

        $converter = $provider !== null
            ? new InCategory('Contact', $ormDefs, $user, $provider)
            : new InCategory('Contact', $ormDefs);

        // 1. MANY_MANY inCategory (Contact.categories)
        $qbMany = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbMany->where(
            $converter->convert(
                $qbMany,
                Item::fromRaw(['type' => 'inCategory', 'attribute' => 'categories', 'value' => 'root-folder-1'])
            )
        );
        $sqlManyMysql = $mysql->composeSelect($qbMany->build());
        $sqlManyPgsql = $pgsql->composeSelect($qbMany->build());
        $this->assertStringContainsString(
            "documentFolderPath.descendor_id IN (SELECT document_folder.id AS `id` FROM `document_folder` WHERE document_folder.assigned_user_id = 'user-1'",
            $sqlManyMysql,
            'BUG-45: InCategory (MANY_MANY) must constrain descendor_id with foreign category ACL on MariaDB.'
        );
        $this->assertStringContainsString(
            '"documentFolderPath"."descendor_id" IN (SELECT "document_folder"."id" AS "id" FROM "document_folder" WHERE "document_folder"."assigned_user_id" = \'user-1\'',
            $sqlManyPgsql,
            'BUG-45: InCategory (MANY_MANY) must constrain descendor_id with foreign category ACL on PostgreSQL.'
        );

        // 2. BELONGS_TO inCategory (Contact.folder)
        $qbBelongsTo = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbBelongsTo->where(
            $converter->convert(
                $qbBelongsTo,
                Item::fromRaw(['type' => 'inCategory', 'attribute' => 'folder', 'value' => 'root-folder-1'])
            )
        );
        $this->assertStringContainsString(
            "documentFolderPath.descendor_id IN (SELECT document_folder.id AS `id` FROM `document_folder` WHERE document_folder.assigned_user_id = 'user-1'",
            $mysql->composeSelect($qbBelongsTo->build()),
            'BUG-45: InCategory (BELONGS_TO) must constrain descendor_id with foreign category ACL.'
        );

        // 3. Internal check (applyAccessControl=false) must NOT restrict descendants.
        if (method_exists($converter, 'setApplyAccessControl')) {
            $converter->setApplyAccessControl(false);
            $qbInternal = SelectBuilder::create()->from('Contact')->select(['id']);
            $qbInternal->where(
                $converter->convert(
                    $qbInternal,
                    Item::fromRaw(['type' => 'inCategory', 'attribute' => 'folder', 'value' => 'root-folder-1'])
                )
            );
            $this->assertStringNotContainsString(
                'assigned_user_id',
                $mysql->composeSelect($qbInternal->build())
            );
        }
    }

    public function testR1FindingsWhitespaceBypassBooleanTrueScopeMandatoryNoteCrossInstanceReentrancyAndNoDuplicateArrayJoin(): void
    {
        [$mysql, $pgsql, $ormDefs, $em] = $this->createComposersAndOrm();

        $allowedAccountSq = SelectBuilder::create()
            ->from('Account')
            ->select(['id'])
            ->where(['assignedUserId' => 'user-1'])
            ->build();

        $mockProvider = $this->createMock(ForeignAccessControlProvider::class);
        $mockProvider->method('getJoinConditions')->willReturnCallback(
            static fn (string $e, string $link): ?array => $e === 'Contact' && $link === 'account'
                ? ['id=s' => $allowedAccountSq]
                : null
        );

        $user = $this->createMockUser('user-1');
        $scanner = new Scanner($em);
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(Config\ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $metadata = $this->createMock(Metadata::class);
        $itemConverterFactory = $this->createMock(ItemConverterFactory::class);
        $randomGen = $this->createMock(RandomStringGenerator::class);
        $randomGen->method('generate')->willReturn('Rnd');
        $dateTimeTransformer = new DefaultDateTimeItemTransformer($config, $appConfig);

        $itemGeneral = new ItemGeneralConverter(
            'Contact',
            $user,
            $dateTimeTransformer,
            $scanner,
            $itemConverterFactory,
            $randomGen,
            $ormDefs,
            $config,
            $metadata,
            $appConfig,
            $mockProvider,
        );
        $converter = new Converter($itemGeneral, $scanner, $user, $mockProvider);
        $params = new ConverterParams(useSubQueryIfMany: true, applyAccessControl: true);

        // R1 #1 [CRITICAL]: Whitespace-padded foreign (' accountName') & dotted (' account.name') MUST NOT bypass Scanner!
        foreach ([' accountName', 'accountName ', ' account.name', 'account.name '] as $paddedAttr) {
            $qb = SelectBuilder::create()->from('Contact')->select(['id', 'accountName']);
            $qb->where(
                $converter->convert(
                    $qb,
                    Item::fromRaw(['type' => Type::EQUALS, 'attribute' => $paddedAttr, 'value' => 'Secret']),
                    $params
                )
            );
            $sql = $mysql->composeSelect($qb->build());
            $this->assertStringContainsString(
                "account.id IN (SELECT account.id AS `id` FROM `account` WHERE account.assigned_user_id = 'user-1'",
                $sql,
                "R1 #1: Whitespace-padded attribute '$paddedAttr' must still receive ACL-constrained LEFT JOIN."
            );
        }

        // R1 #5 [MEDIUM]: Foreign ARRAY_* must NOT emit a duplicate unused `LEFT JOIN account AS account` from Scanner!
        $qbArr = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbArr->where(
            $converter->convert(
                $qbArr,
                Item::fromRaw(['type' => Type::ARRAY_NONE_OF, 'attribute' => 'account.tags', 'value' => ['vip']]),
                $params
            )
        );
        $arrSql = $mysql->composeSelect($qbArr->build());
        $this->assertStringContainsString('LEFT JOIN `account` AS `accountArrayFilterRnd`', $arrSql);
        $this->assertStringNotContainsString(
            'LEFT JOIN `account` AS `account`',
            $arrSql,
            'R1 #5: Foreign ARRAY_* must not add a duplicate unused Scanner LEFT JOIN.'
        );

        // R1 #2 [HIGH]: Portal boolean-true scope (Pipeline: mapData->table->Pipeline === true, getLevel === LEVEL_NO,
        //               selectDefs has mandatory, no portalAccessControlFilterResolverClassName) MUST NOT fail closed!
        $portalMeta = [
            'scopes.Pipeline.aclPortal' => 'boolean',
            'selectDefs.Pipeline.accessControlFilterClassNameMap' => [
                'mandatory' => 'Espo\\Classes\\Select\\Pipeline\\AccessControlFilters\\Mandatory',
            ],
            'scopes.Note.acl' => false,
            'scopes.Attachment.acl' => false,
            'scopes.EmailAddress.acl' => false,
        ];
        $realMeta = $this->createMock(Metadata::class);
        $realMeta->method('get')->willReturnCallback(
            static fn (array $p): mixed => $portalMeta[implode('.', $p)] ?? null
        );

        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAcl->method('checkScope')->willReturn(true);
        // Real ScopeData::fromRaw(true)->get(ACTION_READ) returns Table::LEVEL_NO!
        $portalAcl->method('getLevel')->willReturn(Table::LEVEL_NO);
        $portalAcl->method('getMapData')->willReturn((object) [
            'table' => (object) [
                'Pipeline' => true,
            ],
        ]);
        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('createUserAcl')->willReturn($portalAcl);

        $internalAcl = $this->createMock(Acl::class);
        $internalAcl->method('checkScope')->willReturn(true);
        $internalAcl->method('getLevel')->willReturnCallback(
            static fn (string $scope, string $action): string => match ($scope) {
                Note::ENTITY_TYPE, Attachment::ENTITY_TYPE => Table::LEVEL_OWN,
                default => Table::LEVEL_NO,
            }
        );
        $internalAcl->method('getMapData')->willReturn((object) [
            'table' => (object) [
                Note::ENTITY_TYPE => (object) ['read' => 'own'],
                Attachment::ENTITY_TYPE => (object) ['read' => 'own'],
                'EmailAddress' => true,
            ],
        ]);
        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->method('createUserAcl')->willReturn($internalAcl);

        $uamp = $this->createMock(UserAclManagerProvider::class);
        $uamp->method('get')->willReturnCallback(
            static fn (User $u): AclManager => $u->isPortal() ? $portalAclManager : $internalAclManager
        );

        $factory = $this->createMock(InjectableFactory::class);
        $factory->method('createWithBinding')->willReturnCallback(
            function (string $className): object {
                if ($className === AccessControlFilterFactory::class) {
                    $ff = $this->createMock(AccessControlFilterFactory::class);
                    $ff->method('has')->willReturn(true);
                    $ff->method('create')->willReturnCallback(function (): AccessControlFilter {
                        $f = $this->createMock(AccessControlFilter::class);
                        $f->method('apply')->willReturnCallback(
                            static function (SelectBuilder $qb): void {
                                $qb->where(['isActive' => true]);
                            }
                        );

                        return $f;
                    });

                    return $ff;
                }

                if ($className === AccessControlApplier::class) {
                    $ap = $this->createMock(AccessControlApplier::class);
                    $ap->method('apply')->willReturnCallback(
                        static function (SelectBuilder $qb): void {
                            $qb->where(['createdById' => 'user-1']);
                        }
                    );

                    return $ap;
                }

                throw new \RuntimeException("Unexpected $className");
            }
        );

        $provider1 = new ForeignAccessControlProvider($factory, $uamp, $realMeta, $ormDefs);
        $portalUser = $this->createMockUser('portal-1', isPortal: true);
        $pipelineSq = $provider1->getAllowedIdSubQuery('Pipeline', $portalUser);
        $this->assertInstanceOf(
            Select::class,
            $pipelineSq,
            'R1 #2: Portal boolean-true Pipeline with mandatory filter must return mandatory Select, not fail closed false.'
        );
        $this->assertSame(['isActive' => true], $pipelineSq->getWhere()->getRaw());

        // R1 #3 [HIGH]: Mandatory acl:false read=own Note MUST enforce record-level ACL (not return null),
        //               while parent-delegated Attachment and boolean-true EmailAddress remain unrestricted (null).
        $noteSq = $provider1->getAllowedIdSubQuery(Note::ENTITY_TYPE, $user);
        $this->assertInstanceOf(
            Select::class,
            $noteSq,
            'R1 #3: Mandatory acl:false read=own Note must enforce record-level ACL instead of returning null.'
        );
        $this->assertSame(['createdById' => 'user-1'], $noteSq->getWhere()->getRaw());
        $this->assertNull(
            $provider1->getAllowedIdSubQuery(Attachment::ENTITY_TYPE, $user),
            'R1 #3 caveat: Parent-delegated Attachment must remain unrestricted on parent/related joins.'
        );
        $this->assertNull(
            $provider1->getAllowedIdSubQuery('EmailAddress', $user),
            'Non-ACL boolean-true EmailAddress must remain unrestricted.'
        );

        // R1 #4 [MEDIUM]: Cross-instance re-entrancy across TWO separate ForeignAccessControlProvider instances
        //                 (and different $selectAttribute) must fail closed without infinite recursion!
        $crossMeta = $this->createMock(Metadata::class);
        $crossMeta->method('get')->willReturnCallback(
            static fn (array $p): mixed => implode('.', $p) === 'scopes.CycleCross.acl' ? true : null
        );
        $crossAcl = $this->createMock(Acl::class);
        $crossAcl->method('checkScope')->willReturn(true);
        $crossAcl->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $crossAcl->method('getMapData')->willReturn((object) ['table' => (object) ['CycleCross' => (object) ['read' => 'own']]]);
        $crossAclMgr = $this->createMock(AclManager::class);
        $crossAclMgr->method('createUserAcl')->willReturn($crossAcl);
        $crossUamp = $this->createMock(UserAclManagerProvider::class);
        $crossUamp->method('get')->willReturn($crossAclMgr);

        $crossNestedResult = 'not-called';
        $crossFactory = $this->createMock(InjectableFactory::class);
        $crossFactory->method('createWithBinding')->willReturnCallback(
            function () use ($crossFactory, $crossUamp, $crossMeta, $ormDefs, $user, &$crossNestedResult): object {
                $ap = $this->createMock(AccessControlApplier::class);
                $ap->method('apply')->willReturnCallback(
                    static function (SelectBuilder $qb) use ($crossFactory, $crossUamp, $crossMeta, $ormDefs, $user, &$crossNestedResult): void {
                        // Instantiate a BRAND-NEW provider instance AND request a different $selectAttribute!
                        $secondInstance = new ForeignAccessControlProvider($crossFactory, $crossUamp, $crossMeta, $ormDefs);
                        $crossNestedResult = $secondInstance->getAllowedIdSubQuery('CycleCross', $user, 'otherAttr');
                        if ($crossNestedResult === false) {
                            $qb->where(['id=' => []]);
                        }
                    }
                );

                return $ap;
            }
        );

        $firstInstance = new ForeignAccessControlProvider($crossFactory, $crossUamp, $crossMeta, $ormDefs);
        $firstInstance->getAllowedIdSubQuery('CycleCross', $user, 'id');
        $this->assertFalse(
            $crossNestedResult,
            'R1 #4: Cross-instance re-entrancy (even with different selectAttribute) must fail closed with false.'
        );
    }

    public function testR2FindingsFailClosedOnMissingMapEntryLevelNoNullUserAndTrimmedHasRelatedMany(): void
    {
        [$mysql, , $ormDefs, $em] = $this->createComposersAndOrm();

        // R2 #1 [HIGH]: Unregistered scope ($scopeTableEntry === null, $scopeAcl === null) with LEVEL_NO must fail closed!
        $emptyMeta = $this->createMock(Metadata::class);
        $emptyMeta->method('get')->willReturn(null);

        $customSecretAcl = $this->createMock(Acl::class);
        $customSecretAcl->method('checkScope')->willReturn(true);
        $customSecretAcl->method('getLevel')->willReturn(Table::LEVEL_NO);
        $customSecretAcl->method('getMapData')->willReturn((object) ['table' => (object) []]);

        $customSecretAclMgr = $this->createMock(AclManager::class);
        $customSecretAclMgr->method('createUserAcl')->willReturn($customSecretAcl);

        $uamp = $this->createMock(UserAclManagerProvider::class);
        $uamp->method('get')->willReturn($customSecretAclMgr);

        $provider = new ForeignAccessControlProvider(
            $this->createMock(InjectableFactory::class),
            $uamp,
            $emptyMeta,
            $ormDefs,
        );

        $user = $this->createMockUser('user-r2');
        $this->assertFalse(
            $provider->getAllowedIdSubQuery('CustomSecret', $user),
            'R2 #1: Missing mapData->table entry with LEVEL_NO must fail closed (false), not fail open (null).'
        );

        // R2 #2 [MEDIUM]: Converter with $user === null and applyAccessControl: true must fail closed (AND 0)!
        $scanner = new Scanner($em);
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(Config\ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $itemGeneral = new ItemGeneralConverter(
            'Contact',
            $user,
            new DefaultDateTimeItemTransformer($config, $appConfig),
            $scanner,
            $this->createMock(ItemConverterFactory::class),
            $this->createMock(RandomStringGenerator::class),
            $ormDefs,
            $config,
            $emptyMeta,
            $appConfig,
        );
        $converterWithoutUser = new Converter($itemGeneral, $scanner);

        $qb = SelectBuilder::create()->from('Contact')->select(['id']);
        $qb->where(
            $converterWithoutUser->convert(
                $qb,
                Item::fromRaw(['type' => Type::EQUALS, 'attribute' => 'account.name', 'value' => 'Secret']),
                new ConverterParams(useSubQueryIfMany: true, applyAccessControl: true),
            )
        );
        $this->assertStringContainsString(
            'ON contact.account_id = account.id AND account.deleted = 0 AND 0',
            $mysql->composeSelect($qb->build()),
            'R2 #2: Converter constructed without $user must fail closed when applyAccessControl=true.'
        );

        // R2 #3 [LOW]: Scanner::hasRelatedMany() must trim link segment before '.' ('contacts .tags' -> true).
        $this->assertTrue(
            $scanner->hasRelatedMany(
                'Account',
                Item::fromRaw(['type' => Type::ARRAY_ANY_OF, 'attribute' => 'contacts .tags', 'value' => ['vip']]),
            ),
            'R2 #3: Scanner::hasRelatedMany() must trim link segment before dot.'
        );
    }
}
