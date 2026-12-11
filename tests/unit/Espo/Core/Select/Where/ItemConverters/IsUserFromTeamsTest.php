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

namespace tests\unit\Espo\Core\Select\Where\ItemConverters;

use Espo\Core\Binding\BindingContainer;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\InjectableFactory;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\ItemConverters\IsUserFromTeams;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use PHPUnit\Framework\TestCase;

class IsUserFromTeamsTest extends TestCase
{
    private function createOrmDefs(): Defs
    {
        $relationDefs = $this->createMock(RelationDefs::class);
        $relationDefs->method('getType')->willReturn(Entity::BELONGS_TO);
        $relationDefs->method('getForeignEntityType')->willReturn(User::ENTITY_TYPE);
        $relationDefs->method('getKey')->willReturn('assignedUserId');

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasRelation')->with('assignedUser')->willReturn(true);
        $entityDefs->method('getRelation')->with('assignedUser')->willReturn($relationDefs);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        return $defs;
    }

    public function testR19F1AppliesUserAccessControlFilterForNonSystemUserViaInjectableFactory(): void
    {
        $ormDefs = $this->createOrmDefs();

        $user = $this->createMock(User::class);
        $user->method('isSystem')->willReturn(false);
        $user->method('isFetched')->willReturn(true);
        $user->method('hasId')->willReturn(true);

        $aclFilteredUserQuery = SelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->select(['id', 'type'])
            ->where(['id' => 'self-user-id', 'isActive' => true, 'type!=' => User::TYPE_SYSTEM])
            ->build();

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->expects($this->once())->method('from')->with(User::ENTITY_TYPE)->willReturnSelf();
        $coreSelectBuilder->expects($this->once())->method('forUser')->with($user)->willReturnSelf();
        $coreSelectBuilder->expects($this->once())->method('withAccessControlFilter')->willReturnSelf();
        $coreSelectBuilder->expects($this->once())->method('build')->willReturn($aclFilteredUserQuery);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->once())->method('create')->willReturn($coreSelectBuilder);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->once())
            ->method('createWithBinding')
            ->with(
                SelectBuilderFactory::class,
                $this->callback(function (BindingContainer $container) use ($user): bool {
                    return $container->hasByInterface(User::class) &&
                        $container->getByInterface(User::class)->getValue() === $user;
                })
            )
            ->willReturn($selectBuilderFactory);

        $converter = new IsUserFromTeams('Account', $ormDefs, $user);
        $this->assertInstanceOf(
            InjectableFactoryAware::class,
            $converter,
            'R19-F1: IsUserFromTeams must implement InjectableFactoryAware so SelectBuilderFactory is never silently null in DI.'
        );
        $converter->setInjectableFactory($injectableFactory);

        $clause = $converter->convert(
            SelectBuilder::create()->from('Account'),
            Item::fromRaw([
                'type' => 'isUserFromTeams',
                'attribute' => 'assignedUser',
                'value' => ['team-secret'],
            ])
        );

        $raw = $clause->getRaw();
        $outerSub = $raw['assignedUserId=s'] ?? null;
        $this->assertInstanceOf(
            Select::class,
            $outerSub,
            'R19-F1: isUserFromTeams must emit an IN subquery for assignedUserId.'
        );
        $this->assertSame(
            User::ENTITY_TYPE,
            $outerSub->getFrom(),
            'R19-F1: Non-system isUserFromTeams must constrain userId via User ACL subquery, not raw team_user.'
        );

        $outerSubRaw = $outerSub->getRaw();
        $this->assertSame(['id'], $outerSubRaw['select'] ?? null);
        $whereJson = json_encode($outerSubRaw['whereClause'] ?? [], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('self-user-id', $whereJson);

        // Inner team_user subquery must be nested inside User ACL subquery.
        $foundTeamSub = false;
        foreach (($outerSubRaw['whereClause'] ?? []) as $k => $v) {
            if ($k === 'id=s' && $v instanceof Select && $v->getFrom() === Team::RELATIONSHIP_TEAM_USER) {
                $foundTeamSub = true;
            }
            if (is_array($v) && isset($v['id=s']) && $v['id=s'] instanceof Select && $v['id=s']->getFrom() === Team::RELATIONSHIP_TEAM_USER) {
                $foundTeamSub = true;
            }
        }
        $this->assertTrue($foundTeamSub, 'R19-F1: User ACL subquery must intersect with team_user membership subquery.');
    }

    public function testR19F1PreservesDirectTeamUserSubqueryForSystemUserAndLegacyTwoArgConstructor(): void
    {
        $ormDefs = $this->createOrmDefs();

        // 1. Legacy 2-arg constructor BC.
        $legacyConverter = new IsUserFromTeams('Account', $ormDefs);
        $legacyClause = $legacyConverter->convert(
            SelectBuilder::create()->from('Account'),
            Item::fromRaw([
                'type' => 'isUserFromTeams',
                'attribute' => 'assignedUser',
                'value' => ['team-1'],
            ])
        );
        $legacySub = $legacyClause->getRaw()['assignedUserId=s'] ?? null;
        $this->assertInstanceOf(Select::class, $legacySub);
        $this->assertSame(Team::RELATIONSHIP_TEAM_USER, $legacySub->getFrom());

        // 2. System user skips User ACL filtering.
        $systemUser = $this->createMock(User::class);
        $systemUser->method('isSystem')->willReturn(true);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->never())->method('create');

        $systemConverter = new IsUserFromTeams('Account', $ormDefs, $systemUser, $selectBuilderFactory);
        $systemClause = $systemConverter->convert(
            SelectBuilder::create()->from('Account'),
            Item::fromRaw([
                'type' => 'isUserFromTeams',
                'attribute' => 'assignedUser',
                'value' => ['team-1'],
            ])
        );
        $systemSub = $systemClause->getRaw()['assignedUserId=s'] ?? null;
        $this->assertInstanceOf(Select::class, $systemSub);
        $this->assertSame(Team::RELATIONSHIP_TEAM_USER, $systemSub->getFrom());
    }

    public function testR21F3UnfetchedUserFailsClosedWithEmptyInCondition(): void
    {
        $ormDefs = $this->createOrmDefs();

        $unfetchedUser = $this->createMock(User::class);
        $unfetchedUser->method('isSystem')->willReturn(false);
        $unfetchedUser->method('isFetched')->willReturn(false);
        $unfetchedUser->method('hasId')->willReturn(false);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->never())->method('create');

        $converter = new IsUserFromTeams('Account', $ormDefs, $unfetchedUser, $selectBuilderFactory);
        $clause = $converter->convert(
            SelectBuilder::create()->from('Account'),
            Item::fromRaw([
                'type' => 'isUserFromTeams',
                'attribute' => 'assignedUser',
                'value' => ['team-1'],
            ])
        );

        $this->assertSame(['assignedUserId=' => []], $clause->getRaw());

        // Non-system fetched user with neither SelectBuilderFactory nor InjectableFactory must fail closed (never raw team_user).
        $fetchedUser = $this->createMock(User::class);
        $fetchedUser->method('isSystem')->willReturn(false);
        $fetchedUser->method('isFetched')->willReturn(true);
        $fetchedUser->method('hasId')->willReturn(true);

        $noFactoryConverter = new IsUserFromTeams('Account', $ormDefs, $fetchedUser);
        $noFactoryClause = $noFactoryConverter->convert(
            SelectBuilder::create()->from('Account'),
            Item::fromRaw([
                'type' => 'isUserFromTeams',
                'attribute' => 'assignedUser',
                'value' => ['team-1'],
            ])
        );
        $this->assertSame(['assignedUserId=' => []], $noFactoryClause->getRaw());
    }
}
