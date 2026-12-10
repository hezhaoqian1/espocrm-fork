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

namespace tests\unit\Espo\Classes\Select\Email\Where\ItemConverters;

use Espo\Classes\Select\Email\Helpers\JoinHelper;
use Espo\Classes\Select\Email\Where\ItemConverters\InFolder;
use Espo\Core\Name\Link;
use Espo\Core\Select\Where\Item;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\User;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\Tools\Email\Folder;
use PHPUnit\Framework\TestCase;

class InFolderTest extends TestCase
{
    private function createUserMock(string $id): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    /**
     * @param string[] $idList
     * @return EntityCollection<EmailAddress>
     */
    private function createEmailAddressCollection(array $idList): EntityCollection
    {
        /** @var EmailAddress[] $entities */
        $entities = [];

        foreach ($idList as $id) {
            $address = $this->createMock(EmailAddress::class);
            $address->method('getId')->willReturn($id);
            $entities[] = $address;
        }

        return new EntityCollection($entities, EmailAddress::ENTITY_TYPE);
    }

    public function testEmailAddressIdListCachedAcrossRepeatedConversions(): void
    {
        $user = $this->createUserMock('user-1');
        $collection = $this->createEmailAddressCollection(['ea-1', 'ea-2']);

        $relationSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relationSelectBuilder
            ->expects($this->once())
            ->method('find')
            ->willReturn($collection);

        $relation = $this->createMock(RDBRelation::class);
        $relation
            ->expects($this->once())
            ->method('select')
            ->with([Attribute::ID])
            ->willReturn($relationSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->expects($this->once())
            ->method('getRelation')
            ->with($user, Link::EMAIL_ADDRESSES)
            ->willReturn($relation);

        $converter = new InFolder($user, $entityManager, new JoinHelper());

        $inboxWhere = $converter->convert(
            SelectBuilder::create()->from(Email::ENTITY_TYPE),
            Item::fromRaw(['type' => 'inFolder', 'attribute' => 'folderId', 'value' => Folder::INBOX]),
        );

        $sentWhere = $converter->convert(
            SelectBuilder::create()->from(Email::ENTITY_TYPE),
            Item::fromRaw(['type' => 'inFolder', 'attribute' => 'folderId', 'value' => Folder::SENT]),
        );

        $group1Where = $converter->convert(
            SelectBuilder::create()->from(Email::ENTITY_TYPE),
            Item::fromRaw(['type' => 'inFolder', 'attribute' => 'folderId', 'value' => 'group:gf-1']),
        );

        $group2Where = $converter->convert(
            SelectBuilder::create()->from(Email::ENTITY_TYPE),
            Item::fromRaw(['type' => 'inFolder', 'attribute' => 'folderId', 'value' => 'group:gf-2']),
        );

        $this->assertSame(['ea-1', 'ea-2'], $inboxWhere->getRaw()['fromEmailAddressId!=']);
        $this->assertSame(['ea-1', 'ea-2'], $sentWhere->getRaw()['OR']['fromEmailAddressId']);
        $this->assertSame('gf-1', $group1Where->getRaw()['groupFolderId']);
        $this->assertSame(['ea-1', 'ea-2'], $group1Where->getRaw()['fromEmailAddressId!=']);
        $this->assertSame('gf-2', $group2Where->getRaw()['groupFolderId']);
        $this->assertSame(['ea-1', 'ea-2'], $group2Where->getRaw()['fromEmailAddressId!=']);
    }

    public function testEmptyEmailAddressIdListIsAlsoCached(): void
    {
        $user = $this->createUserMock('user-empty');
        $emptyCollection = $this->createEmailAddressCollection([]);

        $relationSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relationSelectBuilder
            ->expects($this->once())
            ->method('find')
            ->willReturn($emptyCollection);

        $relation = $this->createMock(RDBRelation::class);
        $relation
            ->expects($this->once())
            ->method('select')
            ->with([Attribute::ID])
            ->willReturn($relationSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->expects($this->once())
            ->method('getRelation')
            ->with($user, Link::EMAIL_ADDRESSES)
            ->willReturn($relation);

        $converter = new InFolder($user, $entityManager, new JoinHelper());

        $inboxWhere = $converter->convert(
            SelectBuilder::create()->from(Email::ENTITY_TYPE),
            Item::fromRaw(['type' => 'inFolder', 'attribute' => 'folderId', 'value' => Folder::INBOX]),
        );

        $group1Where = $converter->convert(
            SelectBuilder::create()->from(Email::ENTITY_TYPE),
            Item::fromRaw(['type' => 'inFolder', 'attribute' => 'folderId', 'value' => 'group:gf-1']),
        );

        $group2Where = $converter->convert(
            SelectBuilder::create()->from(Email::ENTITY_TYPE),
            Item::fromRaw(['type' => 'inFolder', 'attribute' => 'folderId', 'value' => 'group:gf-2']),
        );

        $this->assertArrayNotHasKey('fromEmailAddressId!=', $inboxWhere->getRaw());
        $this->assertSame([], $group1Where->getRaw()['fromEmailAddressId!=']);
        $this->assertSame([], $group2Where->getRaw()['fromEmailAddressId!=']);
    }

    public function testPersonalFolderDoesNotQueryEmailAddresses(): void
    {
        $user = $this->createUserMock('user-pf');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->expects($this->never())
            ->method('getRelation');

        $converter = new InFolder($user, $entityManager, new JoinHelper());
        $qb = SelectBuilder::create()->from(Email::ENTITY_TYPE);

        $where = $converter->convert(
            $qb,
            Item::fromRaw(['type' => 'inFolder', 'attribute' => 'folderId', 'value' => 'pf-1']),
        );

        $this->assertTrue($qb->hasJoinAlias(Email::ALIAS_INBOX));
        $this->assertSame([
            Email::ALIAS_INBOX . '.inTrash' => false,
            Email::ALIAS_INBOX . '.inArchive' => false,
            Email::ALIAS_INBOX . '.folderId' => 'pf-1',
            'groupFolderId' => null,
            'status' => [
                Email::STATUS_ARCHIVED,
                Email::STATUS_SENT,
            ],
        ], $where->getRaw());
    }
}
