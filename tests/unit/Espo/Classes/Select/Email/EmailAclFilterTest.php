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

namespace tests\unit\Espo\Classes\Select\Email;

use Espo\Classes\Select\Email\Helpers\EmailAddressHelper;
use Espo\Classes\Select\Email\TextFilter;
use Espo\Classes\Select\Email\Where\ItemConverters\EmailAddressEquals;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\AclManager;
use Espo\Core\Select\Text\ConfigProvider;
use Espo\Core\Select\Text\DefaultFilter;
use Espo\Core\Select\Text\Filter\Data;
use Espo\Core\Select\Where\Item;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use PHPUnit\Framework\TestCase;

class EmailAclFilterTest extends TestCase
{
    /**
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenAttrs
     * @param string[] $forbiddenLinks
     */
    private function createAclProvider(
        User $user,
        array $forbiddenFields = [],
        array $forbiddenAttrs = [],
        array $forbiddenLinks = [],
        bool $throwNotAvailable = false,
    ): UserAclManagerProvider {
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenFieldList')->with(Email::ENTITY_TYPE)->willReturn($forbiddenFields);
        $acl->method('getScopeForbiddenAttributeList')->with(Email::ENTITY_TYPE)->willReturn($forbiddenAttrs);
        $acl->method('getScopeForbiddenLinkList')->with(Email::ENTITY_TYPE)->willReturn($forbiddenLinks);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($user)->willReturn($acl);

        $provider = $this->createMock(UserAclManagerProvider::class);
        if ($throwNotAvailable) {
            $provider->method('get')->with($user)->willThrowException(new NotAvailable());
        } else {
            $provider->method('get')->with($user)->willReturn($aclManager);
        }

        return $provider;
    }

    private function createEntityManagerReturningAddressId(?string $id, int &$queryCalls): EntityManager
    {
        $entity = null;
        if ($id !== null) {
            $entity = $this->createMock(EmailAddress::class);
            $entity->method('getId')->willReturn($id);
        }

        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('where')->willReturnSelf();
        $sb->method('findOne')->willReturnCallback(static function () use ($entity, &$queryCalls): ?EmailAddress {
            $queryCalls++;

            return $entity;
        });

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->willReturn($sb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with(EmailAddress::ENTITY_TYPE)->willReturn($repo);

        return $em;
    }

    public function testEmailTextFilterEnforcesAddressFieldReadAclAndOuterAlias(): void
    {
        $user = $this->createMock(User::class);
        $config = $this->createMock(ConfigProvider::class);
        $config->method('getMinLengthForContentSearch')->willReturn(4);

        // 1. Forbidden 'bcc' must restrict EmailEmailAddress subquery to ['to', 'cc', 'rto'] and resolve outer alias.
        $calls1 = 0;
        $defaultFilter1 = $this->createMock(DefaultFilter::class);
        $defaultFilter1->expects($this->never())->method('apply');

        $filter1 = new TextFilter(
            $defaultFilter1,
            $config,
            $this->createEntityManagerReturningAddressId('ea-1', $calls1),
            $user,
            $this->createAclProvider($user, forbiddenFields: ['bcc'], forbiddenAttrs: ['bcc']),
        );

        $qb1 = SelectBuilder::create()->from(Email::ENTITY_TYPE, 'em');
        $filter1->apply($qb1, Data::create('secret@corp.com', ['name']));

        $raw1 = $qb1->build()->getRaw();
        $or1 = $raw1['whereClause']['OR'] ?? [];
        $this->assertCount(2, $or1, 'Expected fromEmailAddressId + filtered EXISTS branches.');
        $this->assertSame(['fromEmailAddressId=' => 'ea-1'], $or1[0]);
        $exists1 = $or1[1]['EXISTS'] ?? null;
        $this->assertInstanceOf(Select::class, $exists1);
        $existsRaw1 = $exists1->getRaw();
        $this->assertSame(['to', 'cc', 'rto'], $existsRaw1['whereClause']['addressType'] ?? null);
        $this->assertSame('em.id', $existsRaw1['whereClause']['sq.emailId=:'] ?? null);

        // 2. Forbidden 'from' + 'to' + 'cc' + 'bcc' (only 'replyTo' readable) omits fromEmailAddressId and restricts to ['rto'].
        $calls2 = 0;
        $filter2 = new TextFilter(
            $this->createMock(DefaultFilter::class),
            $config,
            $this->createEntityManagerReturningAddressId('ea-2', $calls2),
            $user,
            $this->createAclProvider($user, forbiddenFields: ['from', 'to', 'cc', 'bcc']),
        );

        $qb2 = SelectBuilder::create()->from(Email::ENTITY_TYPE, 'sq');
        $filter2->apply($qb2, Data::create('reply@corp.com', ['name']));

        $raw2 = $qb2->build()->getRaw();
        $or2 = $raw2['whereClause']['OR'] ?? [];
        $this->assertCount(1, $or2, 'Forbidden from must omit fromEmailAddressId branch.');
        $exists2 = $or2['EXISTS'] ?? ($or2[0]['EXISTS'] ?? null);
        $this->assertInstanceOf(Select::class, $exists2);
        $existsRaw2 = $exists2->getRaw();
        $this->assertSame(['rto'], $existsRaw2['whereClause']['addressType'] ?? null);
        $this->assertSame('sqEea', $existsRaw2['fromAlias'] ?? null, 'Outer alias "sq" collision must use distinct subquery alias.');
        $this->assertSame('sq.id', $existsRaw2['whereClause']['sqEea.emailId=:'] ?? null);

        // 3. All 5 address fields forbidden -> falls back to DefaultFilter BEFORE querying EmailAddress table.
        $calls3 = 0;
        $defaultApplied = false;
        $defaultFilter3 = $this->createMock(DefaultFilter::class);
        $defaultFilter3->expects($this->once())->method('apply')->willReturnCallback(
            static function () use (&$defaultApplied): void {
                $defaultApplied = true;
            }
        );

        $filter3 = new TextFilter(
            $defaultFilter3,
            $config,
            $this->createEntityManagerReturningAddressId('ea-3', $calls3),
            $user,
            $this->createAclProvider($user, forbiddenFields: ['from', 'to', 'cc', 'bcc', 'replyTo']),
        );

        $qb3 = SelectBuilder::create()->from(Email::ENTITY_TYPE);
        $filter3->apply($qb3, Data::create('secret@corp.com', ['name']));
        $this->assertTrue($defaultApplied);
        $this->assertSame(0, $calls3, 'Must not query EmailAddress when all address fields are forbidden.');

        // 4. All 5 address fields allowed -> omits addressType (exact BC with SelectBuilderTest::testEmailTextSearch1).
        $calls4 = 0;
        $filter4 = new TextFilter(
            $this->createMock(DefaultFilter::class),
            $config,
            $this->createEntityManagerReturningAddressId('ea-4', $calls4),
            $user,
            $this->createAclProvider($user),
        );

        $qb4 = SelectBuilder::create()->from(Email::ENTITY_TYPE);
        $filter4->apply($qb4, Data::create('open@corp.com', ['name']));
        $exists4 = ($qb4->build()->getRaw()['whereClause']['OR'][1]['EXISTS'] ?? null);
        $this->assertInstanceOf(Select::class, $exists4);
        $this->assertArrayNotHasKey('addressType', $exists4->getRaw()['whereClause']);
    }

    public function testEmailAddressEqualsEnforcesAddressFieldReadAclAndFailsClosed(): void
    {
        $user = $this->createMock(User::class);

        // 1. Forbidden 'bcc' restricts EXISTS subquery to ['to', 'cc', 'rto'] and preserves fromEmailAddressId first.
        $helper1 = $this->createMock(EmailAddressHelper::class);
        $helper1->method('getEmailAddressIdByValue')->with('secret@corp.com')->willReturn('ea-1');

        $conv1 = new EmailAddressEquals(
            $helper1,
            $user,
            $this->createAclProvider($user, forbiddenFields: ['bcc']),
        );

        $clause1 = $conv1->convert(
            SelectBuilder::create()->from(Email::ENTITY_TYPE, 'e'),
            Item::fromRaw(['type' => 'equals', 'attribute' => 'emailAddress', 'value' => 'secret@corp.com'])
        );
        $or1 = $clause1->getRaw()['OR'] ?? [];
        $this->assertCount(2, $or1);
        $this->assertSame(['fromEmailAddressId=' => 'ea-1'], $or1[0]);
        $exists1 = $or1[1]['EXISTS'] ?? null;
        $this->assertInstanceOf(Select::class, $exists1);
        $this->assertSame(['to', 'cc', 'rto'], $exists1->getRaw()['whereClause']['addressType'] ?? null);
        $this->assertSame('e.id', $exists1->getRaw()['whereClause']['sq.emailId=:'] ?? null);

        // 2. Forbidden 'emailAddress' or all 5 address fields or NotAvailable -> fail closed [id => null] without helper lookup.
        foreach ([
            $this->createAclProvider($user, forbiddenFields: ['emailAddress']),
            $this->createAclProvider($user, forbiddenFields: ['from', 'to', 'cc', 'bcc', 'replyTo']),
            $this->createAclProvider($user, throwNotAvailable: true),
        ] as $idx => $provider) {
            $helperNever = $this->createMock(EmailAddressHelper::class);
            $helperNever->expects($this->never())->method('getEmailAddressIdByValue');

            $conv = new EmailAddressEquals($helperNever, $user, $provider);
            $clause = $conv->convert(
                SelectBuilder::create()->from(Email::ENTITY_TYPE),
                Item::fromRaw(['type' => 'equals', 'attribute' => 'emailAddress', 'value' => 'secret@corp.com'])
            );

            $this->assertSame(['id' => null], $clause->getRaw(), "Case #{$idx} must fail closed to [id => null].");
        }
    }

    public function testPhoneFieldMetadataIncludesNumericInNotActualFields(): void
    {
        $raw = file_get_contents('application/Espo/Resources/metadata/fields/phone.json');
        $this->assertIsString($raw);
        $defs = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $this->assertContains(
            'numeric',
            $defs['notActualFields'] ?? [],
            'fields/phone.json must list "numeric" in notActualFields so phoneNumberNumeric inherits field-level READ ACL.'
        );
        $this->assertNotContains(
            'numeric',
            $defs['actualFields'] ?? [],
            'actualFields must remain unchanged to preserve Erasor/MassUpdate/FieldValidation BC.'
        );
    }

    public function testEmailFromAndReplyToAclPropagateToFromStringReplyToStringAndReverse(): void
    {
        // 1. DataBuilder propagates Email.from read=no -> fromString/fromName/fromAddress/fromEmailAddress
        //    and Email.replyTo read=no -> replyToString/replyToName/replyToAddress/replyToEmailAddresses.
        $meta = $this->createMock(\Espo\Core\Utils\Metadata::class);
        $meta->method('get')->willReturnCallback(static function (string|array $path): mixed {
            $key = is_array($path) ? implode('.', $path) : $path;

            return match ($key) {
                'entityDefs.Email.fields.from.type',
                'entityDefs.Email.fields.fromString.type',
                'entityDefs.Email.fields.fromName.type',
                'entityDefs.Email.fields.fromAddress.type',
                'entityDefs.Email.fields.replyTo.type',
                'entityDefs.Email.fields.replyToString.type',
                'entityDefs.Email.fields.replyToName.type',
                'entityDefs.Email.fields.replyToAddress.type' => 'varchar',
                'entityDefs.Email.fields.fromEmailAddress.type' => 'link',
                'entityDefs.Email.fields.replyToEmailAddresses.type' => 'linkMultiple',
                'fields.link' => ['actualFields' => ['id'], 'notActualFields' => ['name']],
                'fields.linkMultiple' => ['actualFields' => ['ids'], 'notActualFields' => ['names']],
                'fields.varchar' => ['actualFields' => ['']],
                default => null,
            };
        });

        $aclMetaProvider = $this->createMock(\Espo\Core\Acl\Map\MetadataProvider::class);
        $aclMetaProvider->method('getScopeList')->willReturn([Email::ENTITY_TYPE]);
        $aclMetaProvider->method('isScopeEntity')->with(Email::ENTITY_TYPE)->willReturn(true);
        $aclMetaProvider->method('getScopeFieldList')->with(Email::ENTITY_TYPE)->willReturn([
            'from', 'fromString', 'fromName', 'fromAddress', 'fromEmailAddress',
            'replyTo', 'replyToString', 'replyToName', 'replyToAddress', 'replyToEmailAddresses',
        ]);
        $aclMetaProvider->method('getPermissionList')->willReturn([]);

        $table = $this->createMock(\Espo\Core\Acl\Table::class);
        $table->method('getScopeData')->willReturn(\Espo\Core\Acl\ScopeData::fromRaw(true));
        $table->method('getFieldData')->willReturnCallback(
            static fn (string $scope, string $field): \Espo\Core\Acl\FieldData => in_array($field, ['from', 'replyTo'], true)
                ? \Espo\Core\Acl\FieldData::fromRaw((object) ['read' => \Espo\Core\Acl\Table::LEVEL_NO, 'edit' => \Espo\Core\Acl\Table::LEVEL_NO])
                : \Espo\Core\Acl\FieldData::fromRaw((object) ['read' => \Espo\Core\Acl\Table::LEVEL_YES, 'edit' => \Espo\Core\Acl\Table::LEVEL_YES])
        );

        $builder = new \Espo\Core\Acl\Map\DataBuilder($aclMetaProvider, new \Espo\Core\Utils\FieldUtil($meta));
        $built = $builder->build($table);

        $forbiddenReadFields = $built->fieldTableQuickAccess->Email->fields->read->no ?? [];
        $forbiddenReadAttrs = $built->fieldTableQuickAccess->Email->attributes->read->no ?? [];

        foreach (['from', 'fromString', 'fromName', 'fromAddress', 'fromEmailAddress', 'replyTo', 'replyToString', 'replyToName', 'replyToAddress', 'replyToEmailAddresses'] as $f) {
            $this->assertContains($f, $forbiddenReadFields, "Email.$f must inherit read=no from from/replyTo.");
        }
        $this->assertContains('fromString', $forbiddenReadAttrs);
        $this->assertContains('fromEmailAddressId', $forbiddenReadAttrs);
        $this->assertContains('replyToString', $forbiddenReadAttrs);

        // 2. Reverse direction: when only fromString / replyToString are denied, TextFilter and EmailAddressEquals
        //    must exclude 'from' and 'rto' respectively.
        $user = $this->createMock(User::class);
        $helper = $this->createMock(EmailAddressHelper::class);
        $helper->method('getEmailAddressIdByValue')->willReturn('ea-9');

        $conv = new EmailAddressEquals(
            $helper,
            $user,
            $this->createAclProvider($user, forbiddenFields: ['fromString', 'replyToString']),
        );
        $clause = $conv->convert(
            SelectBuilder::create()->from(Email::ENTITY_TYPE),
            Item::fromRaw(['type' => 'equals', 'attribute' => 'emailAddress', 'value' => 'a@b.com'])
        );
        $or = $clause->getRaw()['OR'] ?? [];
        $this->assertCount(1, $or, 'Denying fromString must suppress fromEmailAddressId branch.');
        $exists = $or['EXISTS'] ?? null;
        $this->assertInstanceOf(Select::class, $exists, 'Remaining branch must be EXISTS on EmailEmailAddress.');
        $this->assertSame(['to', 'cc', 'bcc'], $exists->getRaw()['whereClause']['addressType'] ?? null);

        // 3. Denying fromAddress / replyToAddress directly must also exclude 'from' and 'rto'.
        $convAddr = new EmailAddressEquals(
            $helper,
            $user,
            $this->createAclProvider($user, forbiddenFields: ['fromAddress', 'replyToAddress']),
        );
        $clauseAddr = $convAddr->convert(
            SelectBuilder::create()->from(Email::ENTITY_TYPE),
            Item::fromRaw(['type' => 'equals', 'attribute' => 'emailAddress', 'value' => 'a@b.com'])
        );
        $orAddr = $clauseAddr->getRaw()['OR'] ?? [];
        $this->assertCount(1, $orAddr, 'Denying fromAddress must suppress fromEmailAddressId branch.');
        $existsAddr = $orAddr['EXISTS'] ?? null;
        $this->assertInstanceOf(Select::class, $existsAddr);
        $this->assertSame(['to', 'cc', 'bcc'], $existsAddr->getRaw()['whereClause']['addressType'] ?? null);
    }
}
