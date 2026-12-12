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

namespace tests\unit\Espo\Tools\DataPrivacy;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\EmailAddress\AccessChecker as EmailAddressAccessChecker;
use Espo\Core\FieldProcessing\PhoneNumber\AccessChecker as PhoneNumberAccessChecker;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\DataPrivacy\Erasor;
use PHPUnit\Framework\TestCase;

class ErasorTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>> $contactFieldDefs
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenAttributes
     * @param string[] $forbiddenLinks
     */
    private function createErasor(
        array $contactFieldDefs,
        array $forbiddenFields = [],
        array $forbiddenAttributes = [],
        array $forbiddenLinks = [],
    ): Erasor {
        $metadataMap = [
            'fields' => [
                'personName' => [
                    'actualFields' => ['salutation', 'first', 'last', 'middle'],
                    'notActualFields' => [''],
                    'naming' => 'prefix',
                ],
                'address' => [
                    'actualFields' => ['street', 'city', 'state', 'country', 'postalCode'],
                    'naming' => 'suffix',
                ],
                'email' => [
                    'actualFields' => ['isOptedOut', 'isInvalid', '', 'data'],
                    'notActualFields' => [],
                ],
                'phone' => [
                    'actualFields' => ['isOptedOut', 'isInvalid', '', 'data'],
                    'notActualFields' => [],
                ],
                'varchar' => [],
                'enum' => [],
                'bool' => [],
            ],
            'entityDefs' => [
                'Contact' => [
                    'fields' => $contactFieldDefs,
                ],
            ],
            'entityAcl' => [],
        ];

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (string|array $key, mixed $default = null) use ($metadataMap): mixed {
                $parts = is_array($key) ? $key : explode('.', $key);
                $cursor = $metadataMap;

                foreach ($parts as $part) {
                    if (!is_array($cursor) || !array_key_exists($part, $cursor)) {
                        return $default;
                    }

                    $cursor = $cursor[$part];
                }

                return $cursor;
            }
        );

        $fieldUtil = new FieldUtil($metadata);

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->willReturn(Table::LEVEL_YES);
        $acl->method('getScopeForbiddenFieldList')->willReturn($forbiddenFields);
        $acl->method('getScopeForbiddenAttributeList')->willReturn($forbiddenAttributes);
        $acl->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link, string $action = Table::ACTION_READ): bool =>
                !($scope === 'Contact' && $action === Table::ACTION_EDIT && in_array($link, $forbiddenLinks, true))
        );

        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->expects($this->never())->method('get');

        $entityManager = $this->createMock(EntityManager::class);
        $user = $this->createMock(User::class);

        $erasor = new Erasor(
            $recordServiceContainer,
            $this->createMock(EmailAddressAccessChecker::class),
            $this->createMock(PhoneNumberAccessChecker::class),
        );
        $erasor->setAcl($acl);
        $erasor->setMetadata($metadata);
        $erasor->setFieldUtil($fieldUtil);
        $erasor->setEntityManager($entityManager);
        $erasor->setUser($user);

        return $erasor;
    }

    public function testSubFieldReadOnlyAfterCreateBlocksCompositeParentErase(): void
    {
        $erasor = $this->createErasor([
            'name' => ['type' => 'personName'],
            'salutationName' => ['type' => 'enum'],
            'firstName' => ['type' => 'varchar'],
            'lastName' => ['type' => 'varchar', 'readOnlyAfterCreate' => true],
        ]);

        $this->expectException(Forbidden::class);
        $erasor->erase('Contact', 'c-1', ['name']);
    }

    public function testCompositeParentReadOnlyAfterCreateBlocksSubFieldErase(): void
    {
        $erasor = $this->createErasor([
            'name' => ['type' => 'personName', 'readOnlyAfterCreate' => true],
            'salutationName' => ['type' => 'enum'],
            'firstName' => ['type' => 'varchar'],
            'lastName' => ['type' => 'varchar'],
        ]);

        $this->expectException(Forbidden::class);
        $erasor->erase('Contact', 'c-1', ['lastName']);
    }

    public function testForbiddenParentFieldBlocksSubFieldEvenWhenAttributeListIsNotExpanded(): void
    {
        $erasor = $this->createErasor(
            [
                'address' => ['type' => 'address'],
                'addressStreet' => ['type' => 'varchar'],
                'addressCity' => ['type' => 'varchar'],
            ],
            forbiddenFields: ['address'],
            forbiddenAttributes: [],
        );

        $this->expectException(Forbidden::class);
        $erasor->erase('Contact', 'c-1', ['addressStreet']);
    }

    public function testUnknownFieldNameIsRejectedBeforeOpeningTransaction(): void
    {
        $erasor = $this->createErasor([
            'name' => ['type' => 'personName'],
            'lastName' => ['type' => 'varchar'],
        ]);

        $this->expectException(Forbidden::class);
        $erasor->erase('Contact', 'c-1', ['doesNotExist']);
    }

    public function testForbiddenEmailAndPhoneLinksBlockSynthesizedOptOutAndInvalidSubFields(): void
    {
        $defs = [
            'emailAddress' => ['type' => 'email'],
            'emailAddressIsOptedOut' => ['type' => 'bool'],
            'emailAddressIsInvalid' => ['type' => 'bool'],
            'phoneNumber' => ['type' => 'phone'],
            'phoneNumberIsOptedOut' => ['type' => 'bool'],
            'phoneNumberIsInvalid' => ['type' => 'bool'],
        ];

        foreach (['emailAddressIsOptedOut', 'emailAddressIsInvalid'] as $subField) {
            $erasor = $this->createErasor($defs, forbiddenLinks: ['emailAddresses']);
            $blocked = false;
            try {
                $erasor->erase('Contact', 'c-1', [$subField]);
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue($blocked, "Forbidden link emailAddresses must block erasing '{$subField}'.");
        }

        foreach (['phoneNumberIsOptedOut', 'phoneNumberIsInvalid'] as $subField) {
            $erasor = $this->createErasor($defs, forbiddenLinks: ['phoneNumbers']);
            $blocked = false;
            try {
                $erasor->erase('Contact', 'c-1', [$subField]);
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue($blocked, "Forbidden link phoneNumbers must block erasing '{$subField}'.");
        }
    }
}
