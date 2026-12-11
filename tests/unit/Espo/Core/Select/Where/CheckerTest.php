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
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Select\Helpers\EntityHelper;
use Espo\Core\Select\Where\Checker;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Params;
use Espo\ORM\BaseEntity as Entity;
use Espo\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

class CheckerTest extends TestCase
{
    /** @var Checker|null */
    protected $checker = null;
    protected ?EntityManager $entityManager = null;
    /** @var Acl|null  */
    protected $acl = null;

    protected ?EntityHelper $entityHelper = null;

    protected ?string $entityType = null;
    protected ?string $foreignEntityType = null;

    private $entity;
    private $foreignEntity;
    private $params;

    protected function setUp() : void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->acl = $this->createMock(Acl::class);
        $systemRestriction = $this->createMock(Acl\SystemRestriction::class);
        $this->entityHelper = $this->createMock(EntityHelper::class);

        $systemRestriction
            ->method('checkAttributeRead')
            ->willReturn(true);

        $systemRestriction
            ->method('checkLinkRead')
            ->willReturn(true);

        $systemRestriction
            ->method('checkFieldRead')
            ->willReturn(true);

        $this->entityType = 'Test';
        $this->foreignEntityType = 'TestForeign';

        $this->checker = new Checker(
            entityType: $this->entityType,
            entityManager: $this->entityManager,
            acl: $this->acl,
            systemRestriction: $systemRestriction,
            entityHelper: $this->entityHelper,
        );

        $this->params = $this->createMock(Params::class);
        $this->entity = $this->createMock(Entity::class);
        $this->foreignEntity = $this->createMock(Entity::class);

        $this->entityManager
            ->expects($this->any())
            ->method('getNewEntity')
            ->willReturnMap([
                [$this->entityType, $this->entity],
                [$this->foreignEntityType, $this->foreignEntity],
            ]);
    }

    /** @noinspection PhpUnhandledExceptionInspection */
    public function testAttributeExistence1()
    {
        $this->params
            ->expects($this->any())
            ->method('forbidComplexExpressions')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('applyPermissionCheck')
            ->willReturn(false);

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'test1',
                    'value' => 'value1',
                ],
                [
                    'type' => 'equals',
                    'attribute' => 'TEST:(test2)',
                    'value' => 'value2',
                ],
                [
                    'type' => 'linkedWith',
                    'attribute' => 'test3',
                    'value' => 'value3',
                ],
            ],
        ]);

        $this->entity
            ->expects(self::any())
            ->method('hasAttribute')
            ->willReturnMap([
                ['test1', true],
                ['test2', true],
            ]);

        $this->entityHelper
            ->method('getRelationEntityType')
            ->willReturnMap([
                [$this->entity, 'test3', 'AnotherEntity'],
            ]);

        $another = $this->createMock(Entity::class);

        $this->entityManager
            ->method('getEntityById')
            ->willReturnMap([
                ['AnotherEntity', 'value3', $another]
            ]);

        $this->entity
            ->method('hasRelation')
            ->with('test3')
            ->willReturn(true);

        $this->checker->check($item, $this->params);
    }

    /** @noinspection PhpUnhandledExceptionInspection */
    public function testAttributeExistence2()
    {
        $this->params
            ->expects($this->any())
            ->method('forbidComplexExpressions')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('applyPermissionCheck')
            ->willReturn(false);

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'test1',
                    'value' => 'value1',
                ],
            ],
        ]);

        $this->entity
            ->expects(self::any())
            ->method('hasAttribute')
            ->willReturnMap([
                ['test1', false]
            ]);

        $this->expectException(BadRequest::class);

        $this->checker->check($item, $this->params);
    }

    /** @noinspection PhpUnhandledExceptionInspection */
    public function testAttributeExistence3()
    {
        $this->params
            ->expects($this->any())
            ->method('forbidComplexExpressions')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('applyPermissionCheck')
            ->willReturn(false);

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'linkedWith',
                    'attribute' => 'test3',
                    'value' => 'value3',
                ],
            ],
        ]);

        $this->entity
            ->expects($this->once())
            ->method('hasRelation')
            ->with('test3')
            ->willReturn(false);

        $this->expectException(BadRequest::class);

        $this->checker->check($item, $this->params);
    }

    /** @noinspection PhpUnhandledExceptionInspection */
    public function testPermissions1()
    {
        $this->params
            ->expects($this->any())
            ->method('forbidComplexExpressions')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('applyPermissionCheck')
            ->willReturn(true);

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'test1',
                    'value' => 'value1',
                ],
                [
                    'type' => 'equals',
                    'attribute' => 'test3.test2',
                    'value' => 'value2',
                ],
                [
                    'type' => 'linkedWith',
                    'attribute' => 'test3',
                    'value' => 'value3',
                ],
            ],
        ]);

        $this->entity
            ->expects($this->any())
            ->method('hasAttribute')
            ->willReturn(true);

        $this->entity
            ->expects($this->any())
            ->method('hasRelation')
            ->with('test3')
            ->willReturn(true);

        $this->entityHelper
            ->expects($this->any())
            ->method('getRelationEntityType')
            ->with($this->entity, 'test3')
            ->willReturn($this->foreignEntityType);

        $this->foreignEntity
            ->expects($this->any())
            ->method('hasAttribute')
            ->willReturnMap([
                ['test2', true],
            ]);

        $this->acl
            ->expects($this->any())
            ->method('getScopeForbiddenAttributeList')
            ->willReturnMap([
                [$this->entityType, Table::ACTION_READ, Table::LEVEL_NO, []],
                [$this->foreignEntityType, Table::ACTION_READ, Table::LEVEL_NO, []],
            ]);

        $this->acl
            ->expects($this->any())
            ->method('getScopeForbiddenFieldList')
            ->with($this->entityType)
            ->willReturn([]);

        $this->acl
            ->expects($this->any())
            ->method('getScopeForbiddenLinkList')
            ->with($this->entityType)
            ->willReturn([]);

        $this->acl
            ->expects($this->any())
            ->method('checkScope')
            ->with($this->foreignEntityType, Table::ACTION_READ)
            ->willReturn(true);

        $foreign = $this->createMock(Entity::class);

        $this->entityManager
            ->expects($this->any())
            ->method('getEntityById')
            ->willReturnMap([
                [$this->foreignEntityType, 'value3', $foreign]
            ]);

        $this->acl
            ->expects($this->any())
            ->method('checkEntityRead')
            ->willReturnMap([
                [$foreign, true]
            ]);

        $this->entity
            ->method('hasRelation')
            ->with('test3')
            ->willReturn(true);

        $this->entityHelper
            ->method('getRelationEntityType')
            ->willReturnMap([
                [$this->entity, 'test3', $this->foreignEntityType],
            ]);

        $this->checker->check($item, $this->params);

        $this->assertTrue(true);
    }

    public function testPermissions2()
    {
        $this->params
            ->expects($this->any())
            ->method('forbidComplexExpressions')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('applyPermissionCheck')
            ->willReturn(true);

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'test1',
                    'value' => 'value1',
                ],
            ],
        ]);

        $this->entity
            ->expects($this->any())
            ->method('hasAttribute')
            ->willReturn(true);

        $this->entity
            ->expects($this->any())
            ->method('hasRelation')
            ->with('test3')
            ->willReturn(true);

        $this->acl
            ->expects($this->any())
            ->method('getScopeForbiddenAttributeList')
            ->with($this->entityType)
            ->willReturn(['test1']);

        $this->expectException(Forbidden::class);

        /** @noinspection PhpUnhandledExceptionInspection */
        $this->checker->check($item, $this->params);
    }

    /** @noinspection PhpUnhandledExceptionInspection */
    public function testPermissions3()
    {
        $this->params
            ->expects($this->any())
            ->method('forbidComplexExpressions')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('applyPermissionCheck')
            ->willReturn(true);

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'test3.test2',
                    'value' => 'value2',
                ],
            ],
        ]);

        $this->entity
            ->expects($this->any())
            ->method('hasAttribute')
            ->willReturn(true);

        $this->entity
            ->expects($this->any())
            ->method('hasRelation')
            ->with('test3')
            ->willReturn(true);

        $this->entityHelper
            ->expects($this->any())
            ->method('getRelationEntityType')
            ->with($this->entity, 'test3')
            ->willReturn($this->foreignEntityType);

        $this->foreignEntity
            ->expects($this->any())
            ->method('hasAttribute')
            ->willReturnMap([
                ['test2', true],
            ]);

        $this->acl
            ->expects($this->any())
            ->method('checkScope')
            ->with($this->foreignEntityType, Table::ACTION_READ)
            ->willReturn(false);

        $this->expectException(Forbidden::class);

        $this->checker->check($item, $this->params);
    }

    /** @noinspection PhpUnhandledExceptionInspection */
    public function testPermissions4()
    {
        $this->params
            ->expects($this->any())
            ->method('forbidComplexExpressions')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('applyPermissionCheck')
            ->willReturn(true);

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'linkedWith',
                    'attribute' => 'test3',
                    'value' => 'value3',
                ],
            ],
        ]);

        $this->entity
            ->expects($this->any())
            ->method('hasAttribute')
            ->willReturn(true);

        $this->entity
            ->expects($this->any())
            ->method('hasRelation')
            ->with('test3')
            ->willReturn(true);

        $this->entityHelper
            ->expects($this->any())
            ->method('getRelationEntityType')
            ->with($this->entity, 'test3')
            ->willReturn($this->foreignEntityType);

        $this->foreignEntity
            ->expects($this->any())
            ->method('hasAttribute')
            ->willReturnMap([
                ['test2', true],
            ]);

        $this->acl
            ->expects($this->any())
            ->method('checkScope')
            ->with($this->foreignEntityType, Table::ACTION_READ)
            ->willReturn(false);

        $this->expectException(Forbidden::class);

        $this->checker->check($item, $this->params);
    }

    /** @noinspection PhpUnhandledExceptionInspection */
    public function testComplexExpressions1()
    {
        $this->params
            ->expects($this->any())
            ->method('forbidComplexExpressions')
            ->willReturn(true);

        $this->params
            ->expects($this->any())
            ->method('applyPermissionCheck')
            ->willReturn(false);

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'TEST:(test2)',
                    'value' => 'value2',
                ]
            ],
        ]);

        $this->expectException(Forbidden::class);

        $this->checker->check($item, $this->params);
    }

    public function testForeignAttributeExistenceBlocksCaseAndSnakeCaseBypass(): void
    {
        $this->params
            ->expects($this->any())
            ->method('forbidComplexExpressions')
            ->willReturn(false);

        $this->params
            ->expects($this->any())
            ->method('applyPermissionCheck')
            ->willReturn(false);

        $this->entity
            ->expects($this->any())
            ->method('hasRelation')
            ->with('test3')
            ->willReturn(true);

        $this->entityHelper
            ->expects($this->any())
            ->method('getRelationEntityType')
            ->with($this->entity, 'test3')
            ->willReturn($this->foreignEntityType);

        $this->foreignEntity
            ->expects($this->any())
            ->method('hasAttribute')
            ->willReturnMap([
                ['validAttr', true],
                ['Password', false],
                ['access_token', false],
                ['password!', false],
            ]);

        foreach (['test3.Password', 'test3.access_token', 'test3.password!', 'test3.a.b'] as $badAttr) {
            $blocked = false;
            try {
                $this->checker->check(
                    Item::fromRaw([
                        'type' => 'equals',
                        'attribute' => $badAttr,
                        'value' => 'x',
                    ]),
                    $this->params
                );
            } catch (BadRequest) {
                $blocked = true;
            }
            $this->assertTrue($blocked, "Checker must reject nonexistent/malformed foreign attribute '{$badAttr}'.");
        }
    }

    public function testR12F7ColonLiteralColumnScopeAclAndForbiddenLinkField(): void
    {
        // 1. QA 01:04 F3 / R12-F7: String literals containing ':' in complex expressions must NOT be split into bogus attributes.
        $paramsAllowComplex = $this->createMock(Params::class);
        $paramsAllowComplex->method('forbidComplexExpressions')->willReturn(false);
        $paramsAllowComplex->method('applyPermissionCheck')->willReturn(true);

        $this->entity
            ->method('hasAttribute')
            ->willReturnCallback(
                static fn (string $attr): bool => in_array($attr, ['name', 'createdAt', 'acceptanceStatusMeetings'], true)
            );
        $this->entity
            ->method('hasRelation')
            ->willReturnCallback(
                static fn (string $rel): bool => in_array($rel, ['test3', 'meetings'], true)
            );
        $this->entityHelper
            ->method('getRelationEntityType')
            ->willReturnMap([
                [$this->entity, 'test3', $this->foreignEntityType],
                [$this->entity, 'meetings', 'Meeting'],
            ]);
        $this->foreignEntity
            ->method('hasAttribute')
            ->willReturnCallback(
                static fn (string $attr): bool => $attr === 'validAttr'
            );

        $allowMeeting = false;
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn(['test3']);
        $this->acl->method('checkScope')->willReturnCallback(
            static function (string $scope) use (&$allowMeeting): bool {
                return $scope !== 'Meeting' || $allowMeeting;
            }
        );

        // Must NOT throw BadRequest on ':' inside string literals.
        $colonException = null;
        try {
            $this->checker->check(
                Item::fromRaw([
                    'type' => 'equals',
                    'attribute' => "CONCAT:(name, ':')",
                    'value' => 'x',
                ]),
                $paramsAllowComplex
            );
            $this->checker->check(
                Item::fromRaw([
                    'type' => 'equals',
                    'attribute' => "EQUAL:(createdAt, '2026-01-01 12:00:00')",
                    'value' => true,
                ]),
                $paramsAllowComplex
            );
        } catch (BadRequest | Forbidden $e) {
            $colonException = $e->getMessage();
        }
        $this->assertNull(
            $colonException,
            'QA 01:04 F3 / R12-F7: Colon inside string literals must not trigger BadRequest/Forbidden.'
        );

        // 2. R12-F7: checkAttributePermissionWithLink() must enforce getScopeForbiddenFieldList($entityType).
        $forbiddenLinkFieldBlocked = false;
        try {
            $this->checker->check(
                Item::fromRaw([
                    'type' => 'equals',
                    'attribute' => 'test3.validAttr',
                    'value' => 'secret',
                ]),
                $paramsAllowComplex
            );
        } catch (Forbidden) {
            $forbiddenLinkFieldBlocked = true;
        }
        $this->assertTrue(
            $forbiddenLinkFieldBlocked,
            'R12-F7: link.attr filter must reject links listed in getScopeForbiddenFieldList().'
        );

        // 3. R12-F7: column* where types must enforce link & foreign scope ACL (e.g. Meeting.read=no).
        $metadata = $this->createMock(\Espo\Core\Utils\Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $path): mixed => match ($path) {
            ['entityDefs', 'Test', 'fields', 'acceptanceStatusMeetings', 'link'] => 'meetings',
            ['entityDefs', 'Test', 'fields', 'acceptanceStatusMeetings', 'column'] => 'status',
            default => null,
        });
        if (method_exists($this->checker, 'setMetadata')) {
            $this->checker->setMetadata($metadata);
        }

        $paramsStrict = $this->createMock(Params::class);
        $paramsStrict->method('forbidComplexExpressions')->willReturn(true);
        $paramsStrict->method('applyPermissionCheck')->willReturn(true);

        $columnBlocked = false;
        try {
            $this->checker->check(
                Item::fromRaw([
                    'type' => 'columnEquals',
                    'attribute' => 'acceptanceStatusMeetings',
                    'value' => 'Accepted',
                ]),
                $paramsStrict
            );
        } catch (Forbidden) {
            $columnBlocked = true;
        }
        $this->assertTrue(
            $columnBlocked,
            'R12-F7: columnEquals on acceptanceStatusMeetings must throw Forbidden when Meeting scope is denied.'
        );

        // Positive BC control: columnEquals must PASS when Meeting scope is allowed.
        $allowMeeting = true;
        $this->checker->check(
            Item::fromRaw([
                'type' => 'columnEquals',
                'attribute' => 'acceptanceStatusMeetings',
                'value' => 'Accepted',
            ]),
            $paramsStrict
        );

        // 4. R12 R2 blocker: Type::EXPRESSION with trailing ':' (e.g. 'password:', 'test3.validAttr:', ':')
        //    must NOT bypass Checker ACL or existence checks.
        foreach (['nonexistentSecret:', 'test3.validAttr:'] as $trailingColonAttr) {
            $blocked = false;
            try {
                $this->checker->check(
                    Item::fromRaw([
                        'type' => 'expression',
                        'attribute' => $trailingColonAttr,
                    ]),
                    $paramsAllowComplex
                );
            } catch (BadRequest | Forbidden) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "R12 R2: Type::EXPRESSION trailing colon attribute '{$trailingColonAttr}' must not bypass Checker."
            );
        }

        $bareColonBlocked = false;
        try {
            $this->checker->check(
                Item::fromRaw([
                    'type' => 'expression',
                    'attribute' => ':',
                ]),
                $paramsAllowComplex
            );
        } catch (BadRequest | Forbidden) {
            $bareColonBlocked = true;
        }
        $this->assertTrue($bareColonBlocked, "R12 R2: Type::EXPRESSION attribute ':' must throw BadRequest.");

        // 5. R12 R3 blockers: leading-colon with whitespace & trailing-whitespace outer-paren differentials.
        foreach (
            [
                " :('test3.validAttr', '')",
                " :('nonexistent', '')",
                "COALESCE:(test3.validAttr, NOW:() ",
                "CONCAT:(nonexistent, LOWER:('a') ",
            ] as $wsBypassAttr
        ) {
            $blocked = false;
            try {
                $this->checker->check(
                    Item::fromRaw([
                        'type' => 'equals',
                        'attribute' => $wsBypassAttr,
                        'value' => 'x',
                    ]),
                    $paramsAllowComplex
                );
            } catch (BadRequest | Forbidden) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "R12 R3: Whitespace/colon differential '{$wsBypassAttr}' must be blocked by Checker."
            );
        }

        foreach ([" :", " 'test3.validAttr' "] as $wsExprAttr) {
            $blocked = false;
            try {
                $this->checker->check(
                    Item::fromRaw([
                        'type' => 'expression',
                        'attribute' => $wsExprAttr,
                    ]),
                    $paramsStrict
                );
            } catch (BadRequest | Forbidden) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "R12 R3: Strict Checker must reject whitespace-padded expression '{$wsExprAttr}'."
            );
        }

        $wsBlankExprBlocked = false;
        try {
            $this->checker->check(
                Item::fromRaw([
                    'type' => 'expression',
                    'attribute' => ' :',
                ]),
                $paramsAllowComplex
            );
        } catch (BadRequest | Forbidden) {
            $wsBlankExprBlocked = true;
        }
        $this->assertTrue($wsBlankExprBlocked, "R12 R3: Type::EXPRESSION ' :' must throw BadRequest.");
    }

    public function testR14F1bIsUserFromTeamsEnforcesUserAndTeamScopesAndRejectsNonUserLinks(): void
    {
        $params = $this->createMock(Params::class);
        $params->method('forbidComplexExpressions')->willReturn(true);
        $params->method('applyPermissionCheck')->willReturn(true);

        $this->entity
            ->method('hasRelation')
            ->willReturnCallback(static fn (string $rel): bool => in_array($rel, ['assignedUser', 'account'], true));

        $this->entityHelper
            ->method('getRelationEntityType')
            ->willReturnMap([
                [$this->entity, 'assignedUser', 'User'],
                [$this->entity, 'account', 'Account'],
            ]);

        $team = $this->createMock(Entity::class);

        $this->entityManager
            ->method('getEntityById')
            ->willReturnMap([
                ['Team', 'team-1', $team],
            ]);

        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $this->acl->method('checkEntityRead')->with($team)->willReturn(true);

        $allowedScopes = ['Team' => true, 'User' => false, 'Account' => true];
        $this->acl->method('checkScope')->willReturnCallback(
            static function (string $scope) use (&$allowedScopes): bool {
                return $allowedScopes[$scope] ?? false;
            }
        );

        // 1. User scope denied, Team scope allowed => MUST throw Forbidden.
        $blockedUserDenied = false;
        try {
            $this->checker->check(
                Item::fromRaw([
                    'type' => 'isUserFromTeams',
                    'attribute' => 'assignedUser',
                    'value' => ['team-1'],
                ]),
                $params
            );
        } catch (Forbidden) {
            $blockedUserDenied = true;
        }
        $this->assertTrue(
            $blockedUserDenied,
            'R14-F1B: isUserFromTeams must deny access when User scope is forbidden.'
        );

        // 2. Non-User link (Account) with both Account & Team allowed => MUST throw Forbidden.
        $blockedNonUserLink = false;
        try {
            $this->checker->check(
                Item::fromRaw([
                    'type' => 'isUserFromTeams',
                    'attribute' => 'account',
                    'value' => ['team-1'],
                ]),
                $params
            );
        } catch (Forbidden) {
            $blockedNonUserLink = true;
        }
        $this->assertTrue(
            $blockedNonUserLink,
            'R14-F1B: isUserFromTeams must reject links whose foreign entity type is not User.'
        );

        // 3. User scope allowed, Team scope denied => MUST throw Forbidden.
        $allowedScopes['User'] = true;
        $allowedScopes['Team'] = false;
        $blockedTeamDenied = false;
        try {
            $this->checker->check(
                Item::fromRaw([
                    'type' => 'isUserFromTeams',
                    'attribute' => 'assignedUser',
                    'value' => ['team-1'],
                ]),
                $params
            );
        } catch (Forbidden) {
            $blockedTeamDenied = true;
        }
        $this->assertTrue(
            $blockedTeamDenied,
            'R14-F1B: isUserFromTeams must deny access when Team scope is forbidden.'
        );

        // 4. Positive BC control: both User and Team scopes allowed + Team readable => PASSES.
        $allowedScopes['Team'] = true;
        $this->checker->check(
            Item::fromRaw([
                'type' => 'isUserFromTeams',
                'attribute' => 'assignedUser',
                'value' => ['team-1'],
            ]),
            $params
        );
    }

    public function testR16F2IsUserFromTeamsEnforcesReadActionAndUserTeamsAndTeamUsersAcl(): void
    {
        $params = $this->createMock(Params::class);
        $params->method('forbidComplexExpressions')->willReturn(true);
        $params->method('applyPermissionCheck')->willReturn(true);

        $this->entity
            ->method('hasRelation')
            ->willReturnCallback(static fn (string $rel): bool => $rel === 'assignedUser');

        $this->entityHelper
            ->method('getRelationEntityType')
            ->willReturnMap([
                [$this->entity, 'assignedUser', 'User'],
            ]);

        $team = $this->createMock(Entity::class);
        $this->entityManager
            ->method('getEntityById')
            ->willReturnMap([
                ['Team', 'team-1', $team],
            ]);

        $this->acl->method('checkEntityRead')->with($team)->willReturn(true);

        $checkScopeArgs = [];
        $this->acl->method('checkScope')->willReturnCallback(
            static function (string $scope, ?string $action = null) use (&$checkScopeArgs): bool {
                $checkScopeArgs[] = [$scope, $action];

                return true;
            }
        );

        $forbiddenFields = ['User' => ['teams'], 'Test' => []];
        $forbiddenLinks = ['User' => [], 'Team' => [], 'Test' => []];
        $this->acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static function (string $scope) use (&$forbiddenFields): array {
                return $forbiddenFields[$scope] ?? [];
            }
        );
        $this->acl->method('getScopeForbiddenLinkList')->willReturnCallback(
            static function (string $scope) use (&$forbiddenLinks): array {
                return $forbiddenLinks[$scope] ?? [];
            }
        );

        // 1. User.teams field read=no => MUST throw Forbidden.
        $blockedUserTeamsField = false;
        try {
            $this->checker->check(
                Item::fromRaw([
                    'type' => 'isUserFromTeams',
                    'attribute' => 'assignedUser',
                    'value' => ['team-1'],
                ]),
                $params
            );
        } catch (Forbidden) {
            $blockedUserTeamsField = true;
        }
        $this->assertTrue($blockedUserTeamsField, 'R16-F2: isUserFromTeams must deny when User.teams field is forbidden.');

        // 2. Team.users link forbidden => MUST throw Forbidden.
        $forbiddenFields['User'] = [];
        $forbiddenLinks['Team'] = ['users'];
        $blockedTeamUsersLink = false;
        try {
            $this->checker->check(
                Item::fromRaw([
                    'type' => 'isUserFromTeams',
                    'attribute' => 'assignedUser',
                    'value' => ['team-1'],
                ]),
                $params
            );
        } catch (Forbidden) {
            $blockedTeamUsersLink = true;
        }
        $this->assertTrue($blockedTeamUsersLink, 'R16-F2: isUserFromTeams must deny when Team.users link is forbidden.');

        // 3. Allowed case passes and MUST have checked checkScope(..., Table::ACTION_READ) on both User and Team.
        $forbiddenLinks['Team'] = [];
        $checkScopeArgs = [];
        $this->checker->check(
            Item::fromRaw([
                'type' => 'isUserFromTeams',
                'attribute' => 'assignedUser',
                'value' => ['team-1'],
            ]),
            $params
        );
        $this->assertContains(['User', Table::ACTION_READ], $checkScopeArgs, 'QA 05:15: checkScope must pass Table::ACTION_READ for User.');
        $this->assertContains(['Team', Table::ACTION_READ], $checkScopeArgs, 'QA 05:15: checkScope must pass Table::ACTION_READ for Team.');
    }

    public function testR16F2CheckScopeReadFailsClosedOnNotImplemented(): void
    {
        $params = $this->createMock(Params::class);
        $params->method('forbidComplexExpressions')->willReturn(true);
        $params->method('applyPermissionCheck')->willReturn(true);

        $this->entity
            ->method('hasRelation')
            ->willReturnCallback(static fn (string $rel): bool => $rel === 'test3');

        $this->entityHelper
            ->method('getRelationEntityType')
            ->willReturnMap([
                [$this->entity, 'test3', $this->foreignEntityType],
            ]);

        $this->foreignEntity
            ->method('hasAttribute')
            ->willReturnCallback(static fn (string $attr): bool => $attr === 'validAttr');

        // Simulate a write-only custom AccessChecker (e.g. ImportEml implementing only AccessCreateChecker):
        // checkScope($scope, ACTION_READ) throws NotImplemented, whereas action-less checkScope($scope) returns true.
        $this->acl->method('checkScope')->willReturnCallback(
            static function (string $scope, ?string $action = null): bool {
                if ($action === Table::ACTION_READ) {
                    throw new \Espo\Core\Acl\Exceptions\NotImplemented();
                }

                return true;
            }
        );

        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->expectException(Forbidden::class);

        $this->checker->check(
            Item::fromRaw([
                'type' => 'equals',
                'attribute' => 'test3.validAttr',
                'value' => 'secret',
            ]),
            $params
        );
    }

    public function testR15F1LeadingColonAndColonAliasRejectedEvenWithoutAclCheck(): void
    {
        $params = $this->createMock(Params::class);
        $params->method('forbidComplexExpressions')->willReturn(false);
        $params->method('applyPermissionCheck')->willReturn(false);

        $this->entity
            ->method('hasAttribute')
            ->willReturnCallback(static fn (string $attr): bool => $attr === 'name');
        $this->entity
            ->method('hasRelation')
            ->willReturnCallback(static fn (string $rel): bool => $rel === 'test3');

        // Util::isAliasArgument() must NOT skip tokens containing ':' (e.g. ':test3.#alias').
        $this->assertSame(
            [':test3.#alias'],
            \Espo\ORM\QueryComposer\Util::getAllAttributesFromComplexExpression(':test3.#alias'),
            'QA 04:05: Util::isAliasArgument() must return false for tokens containing a colon.'
        );

        foreach (
            [
                ':(test3.validAttr)',
                "CONCAT:(name, :('test3.validAttr', ''))",
            ] as $badAttr
        ) {
            $blocked = false;
            try {
                $this->checker->check(
                    Item::fromRaw([
                        'type' => 'equals',
                        'attribute' => $badAttr,
                        'value' => 'x',
                    ]),
                    $params
                );
            } catch (BadRequest | Forbidden) {
                $blocked = true;
            }

            $this->assertTrue(
                $blocked,
                "R15-F1: Checker must reject malformed colon expression/alias '{$badAttr}' even when applyPermissionCheck=false."
            );
        }
    }

    public function testR23ForeignAttributeEnforcesLinkScopeAndForeignAttributeAcl(): void
    {
        // Simulates DocumentFolder.parentName (AttributeType::FOREIGN, relation='parent', foreign='name')
        // when DocumentFolder.name has read=no, AND Contact.assignedUserName (foreign=['firstName', ' ', 'lastName'])
        // when User.lastName has read=no.
        $params = $this->createMock(Params::class);
        $params->method('forbidComplexExpressions')->willReturn(false);
        $params->method('applyPermissionCheck')->willReturn(true);

        $this->entity->method('hasAttribute')->willReturnCallback(
            static fn (string $a): bool => in_array($a, ['parentName', 'assignedUserName'], true)
        );
        $this->entity->method('getAttributeType')->willReturnCallback(
            static fn (string $a): ?string => in_array($a, ['parentName', 'assignedUserName'], true)
                ? \Espo\ORM\Type\AttributeType::FOREIGN
                : null
        );
        $this->entity->method('getAttributeParam')->willReturnMap([
            ['parentName', 'relation', 'parent'],
            ['parentName', 'foreign', 'name'],
            ['assignedUserName', 'relation', 'assignedUser'],
            ['assignedUserName', 'foreign', ['firstName', ' ', 'lastName']],
        ]);
        $this->entity->method('hasRelation')->willReturnCallback(
            static fn (string $r): bool => in_array($r, ['parent', 'assignedUser'], true)
        );

        $this->entityHelper->method('getRelationEntityType')->willReturnMap([
            [$this->entity, 'parent', 'Test'],
            [$this->entity, 'assignedUser', 'User'],
        ]);

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['Test', \Espo\Core\Acl\Table::ACTION_READ, \Espo\Core\Acl\Table::LEVEL_NO, ['name']],
            ['User', \Espo\Core\Acl\Table::ACTION_READ, \Espo\Core\Acl\Table::LEVEL_NO, ['lastName']],
        ]);

        // 1. parentName -> parent.name forbidden -> Forbidden
        $threwParentName = false;
        try {
            $this->checker->check(
                Item::fromRaw(['type' => 'startsWith', 'attribute' => 'parentName', 'value' => 'Secret']),
                $params
            );
        } catch (Forbidden) {
            $threwParentName = true;
        }
        $this->assertTrue($threwParentName, 'AttributeType::FOREIGN parentName must enforce foreign attribute READ ACL.');

        // 2. assignedUserName -> foreign array ['firstName', ' ', 'lastName'] with lastName forbidden -> Forbidden
        $threwUserName = false;
        try {
            $this->checker->check(
                Item::fromRaw(['type' => 'startsWith', 'attribute' => 'assignedUserName', 'value' => 'Admin']),
                $params
            );
        } catch (Forbidden) {
            $threwUserName = true;
        }
        $this->assertTrue($threwUserName, 'AttributeType::FOREIGN array foreign param must enforce READ ACL on every non-space column.');
    }

    public function testR23PersonNameComponentAclOnForeignNameDottedAndDirectAttributes(): void
    {
        $params = $this->createMock(Params::class);
        $params->method('forbidComplexExpressions')->willReturn(false);
        $params->method('applyPermissionCheck')->willReturn(true);

        $metadata = $this->createMock(\Espo\Core\Utils\Metadata::class);
        $metadata->method('get')->willReturnMap([
            [['entityDefs', 'TestForeign', 'fields', 'name', 'type'], null, \Espo\Core\ORM\Type\FieldType::PERSON_NAME],
            [['entityDefs', 'Test', 'fields', 'name', 'type'], null, \Espo\Core\ORM\Type\FieldType::PERSON_NAME],
        ]);
        $this->checker->setMetadata($metadata);

        $config = $this->createMock(\Espo\Core\Utils\Config::class);
        $config->method('get')->with('personNameFormat')->willReturn('firstLast');
        $this->checker->setConfig($config);

        $this->entity->method('hasAttribute')->willReturnCallback(
            static fn (string $a): bool => in_array($a, ['assignedUserName', 'name'], true)
        );
        $this->foreignEntity->method('hasAttribute')->willReturnCallback(
            static fn (string $a): bool => $a === 'name'
        );
        $this->entity->method('getAttributeType')->willReturnCallback(
            static fn (string $a): ?string => $a === 'assignedUserName'
                ? \Espo\ORM\Type\AttributeType::FOREIGN
                : \Espo\ORM\Type\AttributeType::VARCHAR
        );
        // Real EspoCRM ORM metadata uses string foreign='name' (not array) for belongsTo PersonName links.
        $this->entity->method('getAttributeParam')->willReturnMap([
            ['assignedUserName', 'relation', 'assignedUser'],
            ['assignedUserName', 'foreign', 'name'],
        ]);
        $this->entity->method('hasRelation')->willReturnCallback(
            static fn (string $r): bool => $r === 'assignedUser'
        );

        $this->entityHelper->method('getRelationEntityType')->willReturnMap([
            [$this->entity, 'assignedUser', 'TestForeign'],
        ]);

        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['Test', \Espo\Core\Acl\Table::ACTION_READ, \Espo\Core\Acl\Table::LEVEL_NO, ['middleName']],
            ['TestForeign', \Espo\Core\Acl\Table::ACTION_READ, \Espo\Core\Acl\Table::LEVEL_NO, ['lastName']],
        ]);

        // 1. Real foreign='name' (assignedUserName) -> User.lastName forbidden -> Forbidden.
        $threwForeignName = false;
        try {
            $this->checker->check(
                Item::fromRaw(['type' => 'contains', 'attribute' => 'assignedUserName', 'value' => 'Secret']),
                $params
            );
        } catch (Forbidden) {
            $threwForeignName = true;
        }
        $this->assertTrue($threwForeignName, 'Real foreign="name" PersonName attribute must enforce foreign lastName READ ACL.');

        // 2. Dotted assignedUser.name -> User.lastName forbidden -> Forbidden.
        $threwDotted = false;
        try {
            $this->checker->check(
                Item::fromRaw(['type' => 'contains', 'attribute' => 'assignedUser.name', 'value' => 'Secret']),
                $params
            );
        } catch (Forbidden) {
            $threwDotted = true;
        }
        $this->assertTrue($threwDotted, 'Dotted PersonName path must enforce foreign lastName READ ACL.');

        // 3. Local PersonName IS_NULL, IS_NOT_NULL, EVER, and null/omitted equals/notEquals/on/notOn all query
        //    middleName too -> Forbidden when middleName read=no even under firstLast format.
        foreach ([
            ['type' => 'isNull', 'attribute' => 'name'],
            ['type' => 'isNotNull', 'attribute' => 'name'],
            ['type' => 'ever', 'attribute' => 'name'],
            ['type' => 'equals', 'attribute' => 'name', 'value' => null],
            ['type' => 'equals', 'attribute' => 'name'],
            ['type' => 'notEquals', 'attribute' => 'name', 'value' => null],
            ['type' => 'on', 'attribute' => 'name', 'value' => null],
            ['type' => 'notOn', 'attribute' => 'name', 'value' => null],
        ] as $nullRaw) {
            $threwNullMiddle = false;
            try {
                $this->checker->check(Item::fromRaw($nullRaw), $params);
            } catch (Forbidden) {
                $threwNullMiddle = true;
            }
            $this->assertTrue(
                $threwNullMiddle,
                'Null/ever PersonName where item (' . json_encode($nullRaw) . ') must check middleName even under firstLast format.'
            );
        }

        // 4. Local PersonName 'contains' under firstLast with only middleName forbidden -> Allowed.
        $this->checker->check(
            Item::fromRaw(['type' => 'contains', 'attribute' => 'name', 'value' => 'Alice']),
            $params
        );
    }

    public function testR23UserAuth2FACuratedProjectionAllowsAdminAndSystemWhileBlockingNonAdminAndUserData(): void
    {
        $userSeed = $this->createMock(Entity::class);
        $userSeed->method('hasAttribute')->willReturnCallback(
            static fn (string $a): bool => in_array($a, ['auth2FA', 'userDataId'], true)
        );
        $userSeed->method('getAttributeType')->willReturnCallback(
            static fn (string $a): ?string => $a === 'auth2FA'
                ? \Espo\ORM\Type\AttributeType::FOREIGN
                : \Espo\ORM\Type\AttributeType::FOREIGN_ID
        );
        $userSeed->method('getAttributeParam')->willReturnMap([
            ['auth2FA', 'relation', 'userData'],
            ['auth2FA', 'foreign', 'auth2FA'],
        ]);
        $userSeed->method('hasRelation')->willReturnCallback(
            static fn (string $r): bool => $r === 'userData'
        );

        $userDataSeed = $this->createMock(Entity::class);
        $userDataSeed->method('hasAttribute')->willReturnCallback(
            static fn (string $a): bool => in_array($a, ['auth2FA', 'auth2FATotpSecret'], true)
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getNewEntity')->willReturnMap([
            ['User', $userSeed],
            ['UserData', $userDataSeed],
        ]);

        $entityHelper = $this->createMock(EntityHelper::class);
        $entityHelper->method('getRelationEntityType')->with($userSeed, 'userData')->willReturn('UserData');

        // SystemRestriction marks userData link/field as forbidden (matching entityAcl/User.json).
        $sysRestriction = $this->createMock(Acl\SystemRestriction::class);
        $sysRestriction->method('checkLinkRead')->willReturnCallback(
            static fn (string $e, string $l): bool => !($e === 'User' && $l === 'userData')
        );
        $sysRestriction->method('checkFieldRead')->willReturnCallback(
            static fn (string $e, string $f): bool => !($e === 'User' && $f === 'userData')
        );
        $sysRestriction->method('checkAttributeRead')->willReturnCallback(
            static fn (string $e, string $a): bool => !($e === 'User' && $a === 'userDataId')
        );

        // 1. Admin ($aclCheck=true): userData is in forbidden links/fields even for Admin, auth2FA is allowed.
        $adminAcl = $this->createMock(Acl::class);
        $adminAcl->method('checkScope')->willReturn(true);
        $adminAcl->method('getScopeForbiddenLinkList')->willReturnMap([
            ['User', Table::ACTION_READ, Table::LEVEL_NO, ['userData']],
            ['UserData', Table::ACTION_READ, Table::LEVEL_NO, []],
        ]);
        $adminAcl->method('getScopeForbiddenFieldList')->willReturnMap([
            ['User', Table::ACTION_READ, Table::LEVEL_NO, ['userData']],
            ['UserData', Table::ACTION_READ, Table::LEVEL_NO, []],
        ]);
        $adminAcl->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['User', Table::ACTION_READ, Table::LEVEL_NO, ['userDataId', 'userDataName']],
            ['UserData', Table::ACTION_READ, Table::LEVEL_NO, []],
        ]);

        $adminChecker = new Checker('User', $em, $adminAcl, $sysRestriction, $entityHelper);

        $aclParams = $this->createMock(Params::class);
        $aclParams->method('forbidComplexExpressions')->willReturn(false);
        $aclParams->method('applyPermissionCheck')->willReturn(true);

        $sysParams = $this->createMock(Params::class);
        $sysParams->method('forbidComplexExpressions')->willReturn(false);
        $sysParams->method('applyPermissionCheck')->willReturn(false);

        // Admin and system queries can filter User.auth2FA.
        $adminChecker->check(Item::fromRaw(['type' => 'isTrue', 'attribute' => 'auth2FA']), $aclParams);
        $adminChecker->check(Item::fromRaw(['type' => 'isTrue', 'attribute' => 'auth2FA']), $sysParams);

        // Direct userData.auth2FATotpSecret and userDataId remain blocked even for Admin.
        $threwSecret = false;
        try {
            $adminChecker->check(Item::fromRaw(['type' => 'contains', 'attribute' => 'userData.auth2FATotpSecret', 'value' => 'A']), $aclParams);
        } catch (Forbidden) {
            $threwSecret = true;
        }
        $this->assertTrue($threwSecret, 'userData.auth2FATotpSecret must stay blocked even for Admin.');

        $threwUserDataId = false;
        try {
            $adminChecker->check(Item::fromRaw(['type' => 'equals', 'attribute' => 'userDataId', 'value' => '1']), $aclParams);
        } catch (Forbidden) {
            $threwUserDataId = true;
        }
        $this->assertTrue($threwUserDataId, 'userDataId must stay blocked even for Admin.');

        // 2. Non-admin ($aclCheck=true): auth2FA is in forbiddenAttributeList (onlyAdmin) -> Forbidden.
        $nonAdminAcl = $this->createMock(Acl::class);
        $nonAdminAcl->method('checkScope')->willReturn(true);
        $nonAdminAcl->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['User', Table::ACTION_READ, Table::LEVEL_NO, ['auth2FA', 'userDataId']],
            ['UserData', Table::ACTION_READ, Table::LEVEL_NO, []],
        ]);
        $nonAdminChecker = new Checker('User', $em, $nonAdminAcl, $sysRestriction, $entityHelper);

        $threwNonAdmin = false;
        try {
            $nonAdminChecker->check(Item::fromRaw(['type' => 'isTrue', 'attribute' => 'auth2FA']), $aclParams);
        } catch (Forbidden) {
            $threwNonAdmin = true;
        }
        $this->assertTrue($threwNonAdmin, 'Non-admin must be blocked from filtering User.auth2FA.');
    }

    public function testR26DottedForeignAttributeAndDottedPersonNameNullEnforceAcl(): void
    {
        $ormMetadata = new \Espo\ORM\Metadata(
            new class implements \Espo\ORM\MetadataDataProvider {
                /** @return array<string, mixed> */
                public function get(): array
                {
                    return [
                        'Meeting' => [
                            'fields' => ['contact' => ['type' => 'link']],
                            'attributes' => ['id' => ['type' => 'id'], 'contactId' => ['type' => 'foreignId']],
                            'relations' => ['contact' => ['type' => 'belongsTo', 'entity' => 'Contact', 'key' => 'contactId']],
                        ],
                        'Contact' => [
                            'fields' => ['name' => ['type' => 'personName'], 'account' => ['type' => 'link']],
                            'attributes' => [
                                'id' => ['type' => 'id'],
                                'name' => ['type' => 'varchar'],
                                'firstName' => ['type' => 'varchar'],
                                'middleName' => ['type' => 'varchar'],
                                'lastName' => ['type' => 'varchar'],
                                'accountId' => ['type' => 'foreignId'],
                                'accountName' => ['type' => 'foreign', 'relation' => 'account', 'foreign' => 'name'],
                            ],
                            'relations' => ['account' => ['type' => 'belongsTo', 'entity' => 'Account', 'key' => 'accountId']],
                        ],
                        'Account' => [
                            'fields' => ['name' => ['type' => 'varchar']],
                            'attributes' => ['id' => ['type' => 'id'], 'name' => ['type' => 'varchar']],
                            'relations' => [],
                        ],
                    ];
                }
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($ormMetadata->getDefs());
        $em->method('getNewEntity')->willReturnCallback(
            static fn (string $et): Entity => new Entity($et, $ormMetadata->get($et) ?? [])
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(static fn (string $s): bool => $s !== 'Account');
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $s): array => $s === 'Contact' ? ['middleName'] : []
        );

        $sys = $this->createMock(Acl\SystemRestriction::class);
        $sys->method('checkAttributeRead')->willReturn(true);
        $sys->method('checkFieldRead')->willReturn(true);
        $sys->method('checkLinkRead')->willReturn(true);

        $config = $this->createMock(\Espo\Core\Utils\Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k): mixed => $k === 'personNameFormat' ? 'firstLast' : null
        );

        $checker = new Checker('Meeting', $em, $acl, $sys, new EntityHelper($ormMetadata->getDefs()));
        $checker->setConfig($config);

        $params = $this->createMock(Params::class);
        $params->method('forbidComplexExpressions')->willReturn(false);
        $params->method('applyPermissionCheck')->willReturn(true);

        // 1. Dotted FOREIGN attribute contact.accountName must enforce Account scope / Contact.account / Account.name ACL.
        $threwDottedForeign = false;
        try {
            $checker->check(Item::fromRaw(['type' => 'contains', 'attribute' => 'contact.accountName', 'value' => 'Acme']), $params);
        } catch (Forbidden) {
            $threwDottedForeign = true;
        }
        $this->assertTrue($threwDottedForeign, 'Dotted FOREIGN attribute contact.accountName must enforce Account READ ACL.');

        // 2. Dotted PersonName contact.name IS_NULL must enforce Contact.middleName READ ACL even under firstLast format.
        $threwDottedNullMiddle = false;
        try {
            $checker->check(Item::fromRaw(['type' => 'isNull', 'attribute' => 'contact.name']), $params);
        } catch (Forbidden) {
            $threwDottedNullMiddle = true;
        }
        $this->assertTrue($threwDottedNullMiddle, 'Dotted PersonName contact.name IS_NULL must check Contact.middleName.');
    }
}
