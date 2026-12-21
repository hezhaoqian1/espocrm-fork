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
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\InjectableFactory;
use Espo\Core\Select\Helpers\EntityHelper;
use Espo\Core\Select\Helpers\RandomStringGenerator;
use Espo\Core\Select\Where\Checker;
use Espo\Core\Select\Where\Converter;
use Espo\Core\Select\Where\Converter\Params as ConverterParams;
use Espo\Core\Select\Where\DefaultDateTimeItemTransformer;
use Espo\Core\Select\Where\ForeignAccessControlProvider;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Select\Where\ItemConverterFactory;
use Espo\Core\Select\Where\ItemGeneralConverter;
use Espo\Core\Select\Where\Params as WhereParams;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\User;
use Espo\Modules\Crm\Tools\Opportunity\Report\Util as OpportunityReportUtil;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\DefsData;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Wave #227d TDD tests closing all 5 findings from strict 6-class audit `ee1a8f32`:
 * 1. [CRITICAL] groupProcessAndOr() dropping empty-array fail-closed ACL clauses (`id= => []`)
 * 2. [HIGH] Complex-expression wrapping (`LOWER:(title)`, `IF:(hasPortalUser, ...)`) bypassing custom-where ACL
 * 3. [HIGH] ForeignAccessControlProvider skipping parent/related/orphan ownership on BELONGS_TO/HAS_ONE/MANY_MANY Attachment joins
 * 4. [MEDIUM] Non-string `$value` on custom-where LIKE/STARTS_WITH/CONTAINS causing PHP 8.4 warning / null wildcard coercion
 * 5. [MEDIUM] Opportunity\Report\Util::scanSqlStringLiterals() not skipping `--` and `/* * /` SQL comments
 */
class Wave227dAuditClosureTest extends TestCase
{
    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer, Defs, EntityManager}
     */
    private function createComposersAndOrm(): array
    {
        $rawMetadata = [
            'Contact' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'title' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'hasPortalUser' => ['type' => AttributeType::BOOL, 'notStorable' => true],
                    'accountIsInactive' => ['type' => AttributeType::BOOL, 'notStorable' => true],
                    'accountAnyId' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'lastName' => ['type' => AttributeType::VARCHAR],
                    'accountId' => ['type' => AttributeType::FOREIGN_ID],
                    'title' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'hasPortalUser' => ['type' => AttributeType::BOOL, 'notStorable' => true],
                    'accountIsInactive' => ['type' => AttributeType::BOOL, 'notStorable' => true],
                    'accountAnyId' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    'account' => ['type' => RelationType::BELONGS_TO, 'entity' => 'Account', 'key' => 'accountId', 'foreignKey' => 'id'],
                    'accounts' => ['type' => RelationType::MANY_MANY, 'entity' => 'Account', 'relationName' => 'accountContact', 'midKeys' => ['contactId', 'accountId']],
                    'portalUser' => ['type' => RelationType::HAS_ONE, 'entity' => User::ENTITY_TYPE, 'key' => 'id', 'foreignKey' => 'contactId'],
                ],
            ],
            'Document' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'fileId' => ['type' => AttributeType::FOREIGN_ID],
                    'fileName' => ['type' => AttributeType::FOREIGN, 'relation' => 'file', 'foreign' => 'name'],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'fileId' => ['type' => AttributeType::FOREIGN_ID],
                    'fileName' => ['type' => AttributeType::FOREIGN, 'relation' => 'file', 'foreign' => 'name'],
                ],
                'relations' => [
                    'file' => ['type' => RelationType::BELONGS_TO, 'entity' => Attachment::ENTITY_TYPE, 'key' => 'fileId', 'foreignKey' => 'id'],
                    'extraFiles' => ['type' => RelationType::MANY_MANY, 'entity' => Attachment::ENTITY_TYPE, 'relationName' => 'documentAttachment', 'midKeys' => ['documentId', 'attachmentId']],
                ],
            ],
            'Attachment' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'field' => ['type' => AttributeType::VARCHAR],
                    'role' => ['type' => AttributeType::VARCHAR],
                    'parentType' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::VARCHAR],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'field' => ['type' => AttributeType::VARCHAR],
                    'role' => ['type' => AttributeType::VARCHAR],
                    'parentType' => ['type' => AttributeType::VARCHAR],
                    'parentId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::VARCHAR],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'createdById' => ['type' => AttributeType::FOREIGN_ID],
                ],
                'relations' => [],
            ],
            'Account' => [
                'attributes' => ['id' => ['type' => AttributeType::ID], 'deleted' => ['type' => AttributeType::BOOL]],
                'fields' => ['id' => ['type' => AttributeType::ID], 'deleted' => ['type' => AttributeType::BOOL]],
                'relations' => [],
            ],
            'User' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'type' => ['type' => AttributeType::VARCHAR],
                ],
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'type' => ['type' => AttributeType::VARCHAR],
                ],
                'relations' => [],
            ],
            'Opportunity' => [
                'attributes' => ['id' => ['type' => AttributeType::ID], 'deleted' => ['type' => AttributeType::BOOL]],
                'fields' => ['id' => ['type' => AttributeType::ID], 'deleted' => ['type' => AttributeType::BOOL]],
                'relations' => [],
            ],
        ];

        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($rawMetadata);
        $ormMeta = new OrmMetadata($provider);
        $ormDefs = new Defs(new DefsData($ormMeta));

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $v): string => "'" . str_replace("'", "\\'", $v) . "'"
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($ormDefs);
        $em->method('getMetadata')->willReturn($ormMeta);

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (string $type): Entity => new BaseEntity($type, $rawMetadata[$type] ?? ['attributes' => [], 'fields' => [], 'relations' => []], $em)
        );
        $em->method('getNewEntity')->willReturnCallback(static fn (string $t): Entity => $entityFactory->create($t));

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMeta),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMeta),
            $ormDefs,
            $em,
        ];
    }

    private function createMockUser(string $id, bool $isAdmin = false, bool $isPortal = false, bool $isSuperAdmin = false): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isFetched')->willReturn(true);
        $user->method('isSystem')->willReturn(false);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isEffectiveAdmin')->willReturn($isAdmin);
        $user->method('isSuperAdmin')->willReturn($isSuperAdmin);

        return $user;
    }

    public function testFinding1FailClosedAclAndEmptyInClausesSurviveAndOrNotAndSubQuery(): void
    {
        [$mysql, $pgsql, $ormDefs, $em] = $this->createComposersAndOrm();

        $provider = $this->createMock(ForeignAccessControlProvider::class);
        // Simulate 0-team Account read=team user -> provider returns false (fail closed).
        $provider->method('getAllowedIdSubQuery')->willReturn(false);

        $user = $this->createMockUser('u-no-teams');
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(Config\ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $scanner = new Scanner($em);
        $itemGeneral = new ItemGeneralConverter(
            'Contact',
            $user,
            new DefaultDateTimeItemTransformer($config, $appConfig),
            $scanner,
            $this->createMock(ItemConverterFactory::class),
            $this->createMock(RandomStringGenerator::class),
            $ormDefs,
            $config,
            $this->createMock(Metadata::class),
            $appConfig,
            $provider,
        );
        $converter = new Converter($itemGeneral, $scanner, $user, $provider);
        $params = new ConverterParams(useSubQueryIfMany: true, applyAccessControl: true);

        // 1. Nested AND([title='CEO']) MUST remain FALSE (never erased to unconditional TRUE)!
        $qbAnd = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbAnd->where($converter->convert($qbAnd, Item::fromRaw([
            'type' => Type::AND,
            'value' => [
                ['type' => Type::AND, 'value' => [['type' => Type::EQUALS, 'attribute' => 'title', 'value' => 'CEO']]],
            ],
        ]), $params));
        $sqlAndMysql = $mysql->composeSelect($qbAnd->build());
        $sqlAndPgsql = $pgsql->composeSelect($qbAnd->build());
        $this->assertMatchesRegularExpression('/WHERE \(\(FALSE\)\) AND contact\.deleted = 0/', $sqlAndMysql, 'Finding #1: Fail-closed nested AND must emit FALSE on MariaDB.');
        $this->assertMatchesRegularExpression('/WHERE \(\(FALSE\)\) AND "contact"\."deleted" = false/', $sqlAndPgsql, 'Finding #1: Fail-closed nested AND must emit FALSE on PostgreSQL.');

        // 2. AND([title='CEO', lastName='Smith']) MUST keep BOTH FALSE and lastName='Smith'!
        $qbAndCombo = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbAndCombo->where($converter->convert($qbAndCombo, Item::fromRaw([
            'type' => Type::AND,
            'value' => [
                [
                    'type' => Type::AND,
                    'value' => [
                        ['type' => Type::EQUALS, 'attribute' => 'title', 'value' => 'CEO'],
                        ['type' => Type::EQUALS, 'attribute' => 'lastName', 'value' => 'Smith'],
                    ],
                ],
            ],
        ]), $params));
        $sqlCombo = $mysql->composeSelect($qbAndCombo->build());
        $this->assertMatchesRegularExpression('/WHERE \(\(FALSE\) AND \(contact\.last_name = \'Smith\'\)\)/', $sqlCombo, 'Finding #1: Fail-closed clause in compound AND must not be dropped.');

        // 3. NOT([title='CEO']) MUST keep FALSE inside subquery (NOT IN empty -> all rows, NOT 0 rows)!
        $qbNot = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbNot->where($converter->convert($qbNot, Item::fromRaw([
            'type' => Type::NOT,
            'value' => [
                ['type' => Type::EQUALS, 'attribute' => 'title', 'value' => 'CEO'],
            ],
        ]), $params));
        $sqlNot = $mysql->composeSelect($qbNot->build());
        $this->assertMatchesRegularExpression('/NOT IN \(SELECT contact\.id AS `id` FROM `contact` WHERE \(\(FALSE\)\) AND contact\.deleted = 0\)/', $sqlNot, 'Finding #1: NOT([fail-closed]) must keep FALSE inside subquery.');

        // 4. General `in` with empty array inside AND MUST NOT be silently dropped (nor string '0'!).
        $qbEmptyIn = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbEmptyIn->where($converter->convert($qbEmptyIn, Item::fromRaw([
            'type' => Type::AND,
            'value' => [
                [
                    'type' => Type::AND,
                    'value' => [
                        ['type' => Type::IN, 'attribute' => 'lastName', 'value' => []],
                    ],
                ],
            ],
        ]), $params));
        $this->assertStringContainsString('WHERE ((0))', $mysql->composeSelect($qbEmptyIn->build()), 'Finding #1: Empty IN [] inside AND must compile to 0, not be dropped.');

        $qbZeroStr = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbZeroStr->where($converter->convert($qbZeroStr, Item::fromRaw([
            'type' => Type::OR,
            'value' => [
                ['type' => Type::EQUALS, 'attribute' => 'lastName', 'value' => '0'],
            ],
        ]), $params));
        $this->assertStringContainsString("last_name = '0'", $mysql->composeSelect($qbZeroStr->build()), "Finding #1: String '0' inside OR must not be dropped by PHP empty('0').");

        // 5. Float 0.0 / -0.0 inside AND/OR must NOT be dropped by PHP empty(0.0).
        $qbFloatZero = SelectBuilder::create()->from('Contact')->select(['id']);
        $qbFloatZero->where($converter->convert($qbFloatZero, Item::fromRaw([
            'type' => Type::AND,
            'value' => [
                ['type' => Type::EQUALS, 'attribute' => 'lastName', 'value' => 0.0],
                ['type' => Type::OR, 'value' => [['type' => Type::EQUALS, 'attribute' => 'lastName', 'value' => -0.0]]],
            ],
        ]), $params));
        $sqlFloatZero = $mysql->composeSelect($qbFloatZero->build());
        $this->assertStringContainsString('contact.last_name = 0', $sqlFloatZero, 'R1 #2: Float 0.0 inside AND/OR must not be dropped by PHP empty(0.0).');
    }

    public function testFinding2ComplexExpressionsWrappingCustomWhereAttributesAreRejectedInCheckerAndConverter(): void
    {
        [, , $ormDefs, $em] = $this->createComposersAndOrm();

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $sys = $this->createMock(SystemRestriction::class);
        $sys->method('checkAttributeRead')->willReturn(true);
        $sys->method('checkFieldRead')->willReturn(true);
        $sys->method('checkLinkRead')->willReturn(true);

        $checker = new Checker('Contact', $em, $acl, $sys, new EntityHelper($ormDefs));
        $allowComplexParams = WhereParams::fromAssoc(['forbidComplexExpressions' => false, 'applyPermissionCheck' => true]);

        $provider = $this->createMock(ForeignAccessControlProvider::class);
        $provider->method('getAllowedIdSubQuery')->willReturn(false);

        $user = $this->createMockUser('u-2');
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(Config\ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $itemGeneral = new ItemGeneralConverter(
            'Contact',
            $user,
            new DefaultDateTimeItemTransformer($config, $appConfig),
            new Scanner($em),
            $this->createMock(ItemConverterFactory::class),
            $this->createMock(RandomStringGenerator::class),
            $ormDefs,
            $config,
            $this->createMock(Metadata::class),
            $appConfig,
            $provider,
        );
        $itemGeneral->setApplyAccessControl(true);

        $cases = [
            ['type' => Type::EQUALS, 'attribute' => 'LOWER:(title)', 'value' => 'ceo'],
            ['type' => Type::EQUALS, 'attribute' => 'LOWER:((title))', 'value' => 'ceo'],
            ['type' => Type::EQUALS, 'attribute' => 'LOWER: (title)', 'value' => 'ceo'],
            ['type' => Type::EQUALS, 'attribute' => 'LOWER:(.title)', 'value' => 'ceo'],
            ['type' => Type::EQUALS, 'attribute' => 'LOWER:((.title))', 'value' => 'ceo'],
            ['type' => Type::EQUALS, 'attribute' => '.title', 'value' => 'ceo'],
            ['type' => Type::EQUALS, 'attribute' => '(.title.x)', 'value' => 'ceo'],
            ['type' => Type::EQUALS, 'attribute' => 'LOWER:((.title.x))', 'value' => 'ceo'],
            ['type' => Type::EQUALS, 'attribute' => '0.title.x', 'value' => 'ceo'],
            ['type' => Type::EQUALS, 'attribute' => '(.hasPortalUser.x)', 'value' => true],
            ['type' => Type::EQUALS, 'attribute' => '(.accountIsInactive.x)', 'value' => true],
            ['type' => Type::EXPRESSION, 'attribute' => 'LOWER:((title)):', 'value' => 'ceo'],
            ['type' => Type::EQUALS, 'attribute' => 'IF:(hasPortalUser, true, false)', 'value' => true],
            ['type' => Type::EQUALS, 'attribute' => 'IF:(accountIsInactive, true, false)', 'value' => true],
            ['type' => Type::EQUALS, 'attribute' => 'COALESCE:(accountAnyId, \'x\')', 'value' => 'x'],
        ];

        foreach ($cases as $raw) {
            $checkerThrew = false;
            try {
                $checker->check(Item::fromRaw($raw), $allowComplexParams);
            } catch (BadRequest|\Espo\Core\Exceptions\Forbidden) {
                $checkerThrew = true;
            }
            $this->assertTrue($checkerThrew, "Finding #2: Checker must reject complex expression '{$raw['attribute']}' on custom-where attribute.");

            $convThrew = false;
            try {
                $itemGeneral->convert(SelectBuilder::create()->from('Contact'), Item::fromRaw($raw));
            } catch (BadRequest) {
                $convThrew = true;
            }
            $this->assertTrue($convThrew, "Finding #2: ItemGeneralConverter must reject complex expression '{$raw['attribute']}' on custom-where attribute.");
        }

        // R2 Finding A: Leading/trailing whitespace around custom-where attributes (' title ', "\ttitle\n")
        // MUST NOT bypass tryConvertAccessControlledCustomWhere() (must fail closed when provider returns false)!
        [$mysql] = $this->createComposersAndOrm();
        foreach ([' title ', "\ttitle\n", ' accountAnyId '] as $paddedAttr) {
            $qbPad = SelectBuilder::create()->from('Contact')->select(['id']);
            $qbPad->where($itemGeneral->convert($qbPad, Item::fromRaw([
                'type' => Type::EQUALS,
                'attribute' => $paddedAttr,
                'value' => 'CEO',
            ])));
            $sqlPad = $mysql->composeSelect($qbPad->build());
            $this->assertMatchesRegularExpression(
                '/WHERE FALSE AND contact\.deleted = 0/',
                $sqlPad,
                "R2 Finding A: Padded custom-where attribute '{$paddedAttr}' must NOT bypass foreign ACL."
            );
        }
    }

    public function testFinding3BelongsToAndManyManyAttachmentJoinsEnforceParentRelatedAndOrphanOwnershipGuards(): void
    {
        [$mysql, $pgsql, $ormDefs] = $this->createComposersAndOrm();

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $p): mixed => match (implode('.', $p)) {
            'scopes.Attachment.acl' => false,
            'entityDefs.Document.fields' => ['file' => ['type' => 'file']],
            default => null,
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getMapData')->willReturn((object) ['table' => (object) [Attachment::ENTITY_TYPE => (object) ['read' => 'own']]]);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->willReturn($acl);
        $uamp = $this->createMock(UserAclManagerProvider::class);
        $uamp->method('get')->willReturn($aclMgr);

        $provider = new ForeignAccessControlProvider($this->createMock(InjectableFactory::class), $uamp, $metadata, $ormDefs);
        $regularUser = $this->createMockUser('u-regular');

        // 1. BELONGS_TO Document.file MUST enforce parent + related + orphan-creator ownership guards!
        $docFileCond = $provider->getJoinConditions('Document', 'file', $regularUser);
        $this->assertNotNull($docFileCond, 'Finding #3: Document.file BELONGS_TO join must enforce parent/related/orphan ownership guards.');

        $qbDoc = SelectBuilder::create()->from('Document')->select(['id'])->leftJoin('file', null, $docFileCond);
        $sqlDocMysql = $mysql->composeSelect($qbDoc->build());
        $sqlDocPgsql = $pgsql->composeSelect($qbDoc->build());

        $this->assertStringContainsString("file.parent_type = 'Document' AND file.parent_id = document.id", $sqlDocMysql);
        $this->assertStringContainsString("file.related_type = 'Document' AND file.related_id = document.id", $sqlDocMysql);
        $this->assertStringContainsString("file.created_by_id = 'u-regular'", $sqlDocMysql);
        $this->assertStringContainsString('"file"."parent_type" = \'Document\' AND "file"."parent_id" = "document"."id"', $sqlDocPgsql);
        $this->assertStringContainsString('"file"."related_type" = \'Document\' AND "file"."related_id" = "document"."id"', $sqlDocPgsql);
        $this->assertStringContainsString('"file"."created_by_id" = \'u-regular\'', $sqlDocPgsql);

        // 2. MANY_MANY Document.extraFiles MUST enforce parent/related owner-ID subquery (rejecting
        //    soft-deleted / unreadable Document owners) + orphan creator ownership inside Attachment subquery!
        $manyCond = $provider->getJoinConditions('Document', 'extraFiles', $regularUser);
        $this->assertNotNull($manyCond, 'Finding #3: MANY_MANY Attachment join must enforce parent/related/orphan guards.');
        $this->assertArrayHasKey('attachmentId=s', $manyCond);
        $qbMany = SelectBuilder::create()->from('Document')->select(['id'])->leftJoin('extraFiles', null, $manyCond);
        $sqlMany = $mysql->composeSelect($qbMany->build());
        $sqlManyPgsql = $pgsql->composeSelect($qbMany->build());
        $this->assertStringContainsString("attachment.parent_id IN (SELECT document.id AS `id` FROM `document` WHERE document.deleted = 0)", $sqlMany, 'R1 #1: MANY_MANY parentId must be constrained to non-deleted readable Document IDs.');
        $this->assertStringContainsString("attachment.related_id IN (SELECT document.id AS `id` FROM `document` WHERE document.deleted = 0)", $sqlMany, 'R1 #1: MANY_MANY relatedId must be constrained to non-deleted readable Document IDs.');
        $this->assertStringContainsString('"attachment"."related_id" IN (SELECT "document"."id" AS "id" FROM "document" WHERE "document"."deleted" = false)', $sqlManyPgsql);
        $this->assertStringContainsString("attachment.created_by_id = 'u-regular'", $sqlMany);

        // 3. MANY_MANY when Document read=no ($allowedOwner === false): bound Document branches are
        //    omitted completely so only unbound own orphans can match.
        $aclNoDoc = $this->createMock(Acl::class);
        $aclNoDoc->method('checkScope')->willReturnCallback(static fn (string $scope): bool => $scope !== 'Document');
        $aclNoDoc->method('getLevel')->willReturnCallback(static fn (string $scope): string => $scope === 'Document' ? Table::LEVEL_NO : Table::LEVEL_ALL);
        $aclNoDoc->method('getMapData')->willReturn((object) ['table' => (object) [Attachment::ENTITY_TYPE => (object) ['read' => 'own'], 'Document' => false]]);
        $aclNoDoc->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoDoc->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoDoc->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgrNoDoc = $this->createMock(AclManager::class);
        $aclMgrNoDoc->method('createUserAcl')->willReturn($aclNoDoc);
        $uampNoDoc = $this->createMock(UserAclManagerProvider::class);
        $uampNoDoc->method('get')->willReturn($aclMgrNoDoc);
        $providerNoDoc = new ForeignAccessControlProvider($this->createMock(InjectableFactory::class), $uampNoDoc, $metadata, $ormDefs);
        $manyNoDocCond = $providerNoDoc->getJoinConditions('Document', 'extraFiles', $regularUser);
        $this->assertNotNull($manyNoDocCond);
        $qbManyNoDoc = SelectBuilder::create()->from('Document')->select(['id'])->leftJoin('extraFiles', null, $manyNoDocCond);
        $sqlManyNoDoc = $mysql->composeSelect($qbManyNoDoc->build());
        $this->assertStringNotContainsString("parent_type = 'Document'", $sqlManyNoDoc, 'R1 #1: When Document read=no, MANY_MANY must disallow bound Document attachments.');
        $this->assertStringNotContainsString("related_type = 'Document'", $sqlManyNoDoc);
        $this->assertStringContainsString("attachment.created_by_id = 'u-regular'", $sqlManyNoDoc);

        // 4. Non-super effective admin orphan-creator parity (R1 #4):
        //    enforce creator check (null/''/self/allowed-User-or-system) on BELONGS_TO and MANY_MANY.
        $nonSuperAdmin = $this->createMockUser('u-admin', isAdmin: true, isPortal: false, isSuperAdmin: false);
        $aclAdmin = $this->createMock(Acl::class);
        $aclAdmin->method('checkScope')->willReturn(true);
        $aclAdmin->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclAdmin->method('getMapData')->willReturn((object) ['table' => (object) [
            Attachment::ENTITY_TYPE => (object) ['read' => 'all'],
            User::ENTITY_TYPE => (object) ['read' => 'all'],
        ]]);
        $aclAdmin->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAdmin->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclAdmin->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgrAdmin = $this->createMock(AclManager::class);
        $aclMgrAdmin->method('createUserAcl')->willReturn($aclAdmin);
        $uampAdmin = $this->createMock(UserAclManagerProvider::class);
        $uampAdmin->method('get')->willReturn($aclMgrAdmin);
        $metadataAdmin = $this->createMock(Metadata::class);
        $metadataAdmin->method('get')->willReturnCallback(static fn (array $p): mixed => match (implode('.', $p)) {
            'scopes.Attachment.acl' => false,
            'entityDefs.Document.fields' => ['file' => ['type' => 'file']],
            'selectDefs.User.accessControlFilterClassNameMap' => ['mandatory' => 'Espo\\Classes\\Select\\User\\AccessControlFilters\\Mandatory'],
            default => null,
        });
        $applierMock = $this->createMock(\Espo\Core\Select\AccessControl\Applier::class);
        $applierMock->method('apply')->willReturnCallback(static function (SelectBuilder $qb): void {
            $qb->where(['type!=' => User::TYPE_SUPER_ADMIN]);
        });
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($applierMock);
        $providerAdmin = new ForeignAccessControlProvider($injectableFactory, $uampAdmin, $metadataAdmin, $ormDefs);

        $adminBelongsCond = $providerAdmin->getJoinConditions('Document', 'file', $nonSuperAdmin);
        $this->assertNotNull($adminBelongsCond);
        $qbAdminBelongs = SelectBuilder::create()->from('Document')->select(['id'])->leftJoin('file', null, $adminBelongsCond);
        $sqlAdminBelongs = $mysql->composeSelect($qbAdminBelongs->build());
        $this->assertStringContainsString("file.created_by_id = 'u-admin'", $sqlAdminBelongs);
        $this->assertStringContainsString("user.type <> 'super-admin'", $sqlAdminBelongs, 'R1 #4: Non-super effective admin must not read orphan attachments created by super-admin.');
        $this->assertStringContainsString("user.type = 'system'", $sqlAdminBelongs, 'R1 #4: Non-super effective admin retains access to system-created orphans.');
    }

    public function testFinding4NonStringValuesOnCustomWhereLikeOperatorsThrowBadRequest(): void
    {
        [, , $ormDefs, $em] = $this->createComposersAndOrm();

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $sys = $this->createMock(SystemRestriction::class);
        $sys->method('checkAttributeRead')->willReturn(true);
        $sys->method('checkFieldRead')->willReturn(true);
        $sys->method('checkLinkRead')->willReturn(true);

        $checker = new Checker('Contact', $em, $acl, $sys, new EntityHelper($ormDefs));
        $strictParams = WhereParams::fromAssoc(['forbidComplexExpressions' => true, 'applyPermissionCheck' => true]);

        $provider = $this->createMock(ForeignAccessControlProvider::class);
        $provider->method('getAllowedIdSubQuery')->willReturn(null);

        $user = $this->createMockUser('u-4');
        $config = $this->createMock(Config::class);
        $appConfig = $this->createMock(Config\ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');
        $itemGeneral = new ItemGeneralConverter(
            'Contact',
            $user,
            new DefaultDateTimeItemTransformer($config, $appConfig),
            new Scanner($em),
            $this->createMock(ItemConverterFactory::class),
            $this->createMock(RandomStringGenerator::class),
            $ormDefs,
            $config,
            $this->createMock(Metadata::class),
            $appConfig,
            $provider,
        );
        $itemGeneral->setApplyAccessControl(true);

        foreach ([Type::LIKE, Type::NOT_LIKE, Type::STARTS_WITH, Type::ENDS_WITH, Type::CONTAINS, Type::NOT_CONTAINS] as $op) {
            foreach ([['CEO'], null, 42] as $badVal) {
                $item = Item::fromRaw(['type' => $op, 'attribute' => 'title', 'value' => $badVal]);

                $checkerThrew = false;
                try {
                    $checker->check($item, $strictParams);
                } catch (BadRequest) {
                    $checkerThrew = true;
                }
                $this->assertTrue($checkerThrew, "Finding #4: Checker must reject non-string value on Contact.title '{$op}'.");

                $convThrew = false;
                try {
                    $itemGeneral->convert(SelectBuilder::create()->from('Contact'), $item);
                } catch (BadRequest) {
                    $convThrew = true;
                }
                $this->assertTrue($convThrew, "Finding #4: ItemGeneralConverter must reject non-string value on Contact.title '{$op}'.");
            }
        }
    }

    public function testFinding5OpportunityReportUtilSkipsSqlLineAndBlockCommentsContainingApostrophes(): void
    {
        [, , , $em] = $this->createComposersAndOrm();
        $util = new OpportunityReportUtil($this->createMock(Metadata::class), $em);

        // 1. Line comment `-- don't drop\n` before `"joinB"."col" = 1` MUST retain `joinB`!
        $qbLine = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('Account', 'joinB')
            ->join('teams')
            ->having(["-- don't drop\n\"joinB\".\"col\" = 1:" => null]);

        $util->handleDistinctReportQueryBuilder($qbLine, ['teams.id' => 't1']);
        $lineAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbLine->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('joinB', $lineAliases, "Finding #5: Apostrophe in SQL `--` comment must not swallow `joinB`.");
        $this->assertNotContains('teams', $lineAliases);

        // 2. Block comment `/* don't swallow teams.id */` before `joinB.col = 1` MUST retain `joinB` and NOT retain `teams`!
        $qbBlock = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('Account', 'joinB')
            ->join('teams')
            ->having(["/* don't leak teams.id */ joinB.col = 1:" => null]);

        $util->handleDistinctReportQueryBuilder($qbBlock, ['teams.id' => 't1']);
        $blockAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbBlock->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('joinB', $blockAliases, "Finding #5: Apostrophe in SQL `/* */` comment must not swallow `joinB`.");
        $this->assertNotContains('teams', $blockAliases, "Finding #5: `teams.id` inside `/* */` comment must not falsely retain `teams`.");

        // 3. QA W227C-04 (PostgreSQL standard_conforming_strings=on + E'...' escape string literal):
        //    `prefix = 'C:\' AND joinB.col IS NOT NULL AND note = E'it\'s teams.id'` MUST retain `joinB` and NOT retain `teams`!
        $qbPg = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('Account', 'joinB')
            ->join('teams')
            ->having(["prefix = 'C:\\' AND joinB.col IS NOT NULL AND note = E'it\\'s teams.id':" => null]);

        $util->handleDistinctReportQueryBuilder($qbPg, ['teams.id' => 't1']);
        $pgAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbPg->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('joinB', $pgAliases, "W227C-04: PG trailing-backslash literal followed by E'...' must retain `joinB`.");
        $this->assertNotContains('teams', $pgAliases, "W227C-04: `teams.id` inside PG E'...' literal must not falsely retain `teams`.");

        // 4. QA W227C-05: Nested raw-array subquery S2 omitting `from`/`entityType` inside aliased correlated S1
        //    (`from => 'Account', fromAlias => 's1'`) must inherit S1's `from` ('Account' -> `account`) as local alias,
        //    preventing false retention of outer `account` join!
        $qbNested = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('Account', 'account')
            ->join('teams')
            ->having([
                'EXISTS' => [
                    'from' => 'Account',
                    'fromAlias' => 's1',
                    'select' => ['id'],
                    'whereClause' => [
                        'EXISTS' => [
                            // omits `from` / `entityType` -> inherits enclosing S1's `Account` (`account`)
                            'select' => ['id'],
                            'whereClause' => ['account.id:' => 's1.id'],
                        ],
                    ],
                ],
            ]);

        $util->handleDistinctReportQueryBuilder($qbNested, ['teams.id' => 't1']);
        $nestedAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbNested->build()->getRaw()['joins'] ?? []
        );
        $this->assertNotContains('account', $nestedAliases, 'W227C-05: Nested raw subquery omitting `from` must inherit enclosing S1 `from` (`account`) as local alias.');
        $this->assertNotContains('teams', $nestedAliases);

        // 5. R3 #2: Unclosed `/*` after misparsed `'C:\'` under MariaDB NO_BACKSLASH_ESCAPES / PG without `E'...'`
        //    MUST set `$unterminated = true` and trigger Pass 2 fallback so `joinB` is retained!
        $qbUnclosedComment = SelectBuilder::create()
            ->from('Opportunity')
            ->distinct()
            ->select(['id'])
            ->leftJoin('Account', 'joinB')
            ->join('teams')
            ->having(["a = 'C:\\' AND b = '/*' AND joinB.col = 1:" => null]);

        $util->handleDistinctReportQueryBuilder($qbUnclosedComment, ['teams.id' => 't1']);
        $unclosedCommentAliases = array_map(
            static fn (array $j): string => is_string($j[1] ?? null) && $j[1] !== '' ? $j[1] : (string) ($j[0] ?? ''),
            $qbUnclosedComment->build()->getRaw()['joins'] ?? []
        );
        $this->assertContains('joinB', $unclosedCommentAliases, "R3 #2: Unclosed `/*` in Pass 1 must trigger Pass 2 fallback so `joinB` is retained.");
        $this->assertNotContains('teams', $unclosedCommentAliases);
    }
}
