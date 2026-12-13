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

namespace tests\unit\Espo\Classes\FieldValidators;

use Espo\Classes\FieldValidators\UrlMultipleType;
use Espo\Classes\FieldValidators\UrlType;
use Espo\Classes\FieldValidators\VarcharType;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

class UrlFieldValidatorSecurityTest extends TestCase
{
    private const string URI_OPTIONAL_PROTOCOL_PATTERN =
        '([a-zA-Z0-9]+\:\/\/)?[a-zA-Z0-9%\.\/\?\:@\-_=#$!+*\(\)\',]+\.([a-zA-Z0-9%&\.\/\?\:@\-_=#$!+*\(\)\',~])*';

    /**
     * @return array<string, array{0: string}>
     */
    public static function dangerousUrlProvider(): array
    {
        return [
            'javascript double slash' => ['javascript://alert(1)'],
            'javascript uppercase double slash' => ['JAVASCRIPT://example.com/%0aalert(1)'],
            'javascript opaque' => ['javascript:alert(1)'],
            'javascript opaque with dot' => ['javascript:alert(1.2)'],
            'javascript numeric path with dot' => ['javascript:123/a.b'],
            'data double slash' => ['data://text/html;base64,PHNjcmlwdD4='],
            'data opaque' => ['data:text/html,<script>alert(1)</script>'],
            'vbscript double slash' => ['vbscript://foo'],
            'vbscript opaque with dot' => ['vbscript:msgbox(1.0)'],
            'file protocol' => ['file:///etc/passwd'],
            'ftp protocol' => ['ftp://example.com/a'],
            'http opaque without double slash' => ['http:alert(1.2)'],
            'mailto opaque' => ['mailto:a@b.com'],
            'crlf injection' => ["https://example.com/path\r\nX-Injected: 1"],
            'trailing newline with scheme' => ["https://example.com/path\n"],
            'trailing newline schemeless' => ["example.com/path\n"],
            'null byte' => ["https://example.com/path\0"],
            'protocol relative' => ['//evil.com/path'],
            'http empty host' => ['http:///etc/passwd.txt'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function validUrlProvider(): array
    {
        return [
            'https with query and fragment' => ['https://example.com/path?a=1#h'],
            'http with port and path' => ['http://example.com:8080/x'],
            'http localhost with port and path' => ['http://localhost:8080/a'],
            'http ipv4 loopback with port' => ['http://127.0.0.1:8080'],
            'https ipv6 loopback with port' => ['https://[::1]:8080/'],
            'http with userinfo and path' => ['http://user:pass@example.com/path'],
            'uppercase HTTPS scheme' => ['HTTPS://EXAMPLE.COM/path'],
            'punycode idn https' => ['https://xn--r8jz45g.jp/%E8%B7%AF%E5%BE%84'],
            'schemeless domain with path' => ['example.com/path'],
            'schemeless domain with port and path' => ['example.com:8080/path'],
            'schemeless domain with url in query' => ['www.example.com/path?next=https://other.com'],
        ];
    }

    #[DataProvider('dangerousUrlProvider')]
    public function testUrlTypeRejectsDangerousUrl(string $url): void
    {
        $validator = $this->createUrlValidator(protocolRequired: false);
        $entity = $this->createStubEntity(['website' => $url]);

        $this->assertFalse(
            $validator->checkValid($entity, 'website'),
            "UrlType must reject dangerous URL: {$url}"
        );

        $validatorRequired = $this->createUrlValidator(protocolRequired: true);

        $this->assertFalse(
            $validatorRequired->checkValid($entity, 'website'),
            "UrlType (protocolRequired=true) must reject dangerous URL: {$url}"
        );
    }

    #[DataProvider('validUrlProvider')]
    public function testUrlTypeAcceptsValidUrl(string $url): void
    {
        $validator = $this->createUrlValidator(protocolRequired: false);
        $entity = $this->createStubEntity(['website' => $url]);

        $this->assertTrue(
            $validator->checkValid($entity, 'website'),
            "UrlType must accept valid URL: {$url}"
        );
    }

    public function testUrlTypeProtocolRequiredAllowsOnlyHttpAndHttps(): void
    {
        $validator = $this->createUrlValidator(protocolRequired: true);

        $this->assertTrue($validator->checkValid($this->createStubEntity(['website' => 'https://example.com/path?a=1#h']), 'website'));
        $this->assertTrue($validator->checkValid($this->createStubEntity(['website' => 'http://example.com:8080/x']), 'website'));
        $this->assertTrue($validator->checkValid($this->createStubEntity(['website' => 'http://localhost:8080/a']), 'website'));
        $this->assertTrue($validator->checkValid($this->createStubEntity(['website' => 'http://127.0.0.1:8080']), 'website'));
        $this->assertTrue($validator->checkValid($this->createStubEntity(['website' => 'https://[::1]:8080/']), 'website'));
        $this->assertTrue($validator->checkValid($this->createStubEntity(['website' => 'http://user:pass@example.com/path']), 'website'));
        $this->assertFalse($validator->checkValid($this->createStubEntity(['website' => 'example.com/path']), 'website'));
        $this->assertFalse($validator->checkValid($this->createStubEntity(['website' => 'example.com:8080/path']), 'website'));
        $this->assertFalse($validator->checkValid($this->createStubEntity(['website' => 'ftp://example.com/a']), 'website'));
        $this->assertFalse($validator->checkValid($this->createStubEntity(['website' => 'http:alert(1.2)']), 'website'));
        $this->assertFalse($validator->checkValid($this->createStubEntity(['website' => 'mailto:a@b.com']), 'website'));
    }

    #[DataProvider('dangerousUrlProvider')]
    public function testUrlMultipleTypeRejectsDangerousUrl(string $url): void
    {
        $validator = $this->createUrlMultipleValidator(protocolRequired: false);

        $entitySingle = $this->createStubEntity(['websites' => [$url]]);
        $this->assertFalse(
            $validator->checkPattern($entitySingle, 'websites', null),
            "UrlMultipleType must reject dangerous URL: {$url}"
        );

        $entityMixed = $this->createStubEntity(['websites' => ['https://example.com/ok', $url]]);
        $this->assertFalse(
            $validator->checkPattern($entityMixed, 'websites', null),
            "UrlMultipleType must reject dangerous URL in mixed list: {$url}"
        );

        $validatorRequired = $this->createUrlMultipleValidator(protocolRequired: true);

        $this->assertFalse(
            $validatorRequired->checkPattern($entitySingle, 'websites', null),
            "UrlMultipleType (protocolRequired=true) must reject dangerous URL: {$url}"
        );
        $this->assertFalse(
            $validatorRequired->checkPattern($entityMixed, 'websites', null),
            "UrlMultipleType (protocolRequired=true) must reject dangerous URL in mixed list: {$url}"
        );
    }

    public function testUrlMultipleTypeAcceptsValidUrls(): void
    {
        $validator = $this->createUrlMultipleValidator(protocolRequired: false);

        $entity = $this->createStubEntity([
            'websites' => [
                'https://example.com/path?a=1#h',
                'http://example.com:8080/x',
                'http://localhost:8080/a',
                'http://127.0.0.1:8080',
                'https://[::1]:8080/',
                'http://user:pass@example.com/path',
                'example.com/path',
                'example.com:8080/path',
                'https://xn--r8jz45g.jp/%E8%B7%AF%E5%BE%84',
            ],
        ]);

        $this->assertTrue($validator->checkPattern($entity, 'websites', null));
        $this->assertTrue($validator->checkPattern(
            $this->createStubEntity(['websites' => ['http://localhost:8080/a', 'example.com/path']]),
            'websites',
            null
        ));
        $this->assertTrue($validator->checkPattern($this->createStubEntity(['websites' => []]), 'websites', null));
        $this->assertTrue($validator->checkPattern($this->createStubEntity(['websites' => null]), 'websites', null));
    }

    public function testUrlMultipleTypeProtocolRequiredAllowsOnlyHttpAndHttps(): void
    {
        $validator = $this->createUrlMultipleValidator(protocolRequired: true);

        $this->assertTrue($validator->checkPattern(
            $this->createStubEntity(['websites' => ['https://example.com/path']]),
            'websites',
            null
        ));
        $this->assertTrue($validator->checkPattern(
            $this->createStubEntity([
                'websites' => [
                    'https://example.com/path',
                    'http://localhost:8080/a',
                    'http://127.0.0.1:8080',
                    'https://[::1]:8080/',
                    'http://user:pass@example.com/path',
                ],
            ]),
            'websites',
            null
        ));
        $this->assertFalse($validator->checkPattern(
            $this->createStubEntity(['websites' => ['example.com/path']]),
            'websites',
            null
        ));
        $this->assertFalse($validator->checkPattern(
            $this->createStubEntity(['websites' => ['http://localhost:8080/a', 'example.com/path']]),
            'websites',
            null
        ));
        $this->assertFalse($validator->checkPattern(
            $this->createStubEntity(['websites' => ['https://example.com/path', 'example.com:8080/path']]),
            'websites',
            null
        ));
        $this->assertFalse($validator->checkPattern(
            $this->createStubEntity(['websites' => ['ftp://example.com/a']]),
            'websites',
            null
        ));
    }

    public function testUrlMultipleTypeRejectsNonStringItemsWithoutTypeError(): void
    {
        $validator = $this->createUrlMultipleValidator();

        $invalidPayloads = [
            [123],
            [['nested']],
            [null],
            [new stdClass()],
            ['https://example.com/ok', 42],
            ['https://example.com/ok', ['nested']],
            'not-an-array',
        ];

        foreach ($invalidPayloads as $payload) {
            $entity = $this->createStubEntity(['websites' => $payload]);

            $this->assertFalse(
                $validator->checkPattern($entity, 'websites', null),
                'UrlMultipleType::checkPattern must safely return false for non-string items or non-array values.'
            );
        }
    }

    private function createUrlValidator(bool $protocolRequired): UrlType
    {
        return new UrlType(
            $this->createMetadata(),
            $this->createMock(VarcharType::class),
            $this->createDefs($protocolRequired),
        );
    }

    private function createUrlMultipleValidator(bool $protocolRequired = false): UrlMultipleType
    {
        return new UrlMultipleType(
            $this->createMetadata(),
            $this->createDefs($protocolRequired),
        );
    }

    private function createDefs(bool $protocolRequired): Defs
    {
        $fieldDefs = $this->createMock(FieldDefs::class);
        $fieldDefs->method('getParam')
            ->with('protocolRequired')
            ->willReturn($protocolRequired);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetField')->willReturn($fieldDefs);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturn($entityDefs);

        return $defs;
    }

    private function createMetadata(): Metadata
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['app', 'regExpPatterns', 'uriOptionalProtocol', 'pattern'])
            ->willReturn(self::URI_OPTIONAL_PROTOCOL_PATTERN);

        return $metadata;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createStubEntity(array $values): CoreEntity
    {
        $entity = new CoreEntity('Account', [
            'attributes' => [
                'id' => ['type' => 'id'],
                'website' => ['notStorable' => true],
                'websites' => ['notStorable' => true],
            ],
        ]);

        foreach ($values as $key => $value) {
            $entity->set($key, $value);
        }

        return $entity;
    }
}
