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

namespace tests\unit\Espo\Tools\UserSecurity\Password;

use Espo\Tools\UserSecurity\Password\Recovery\UrlValidatorUtil;
use PHPUnit\Framework\TestCase;

class UrlValidatorUtilTest extends TestCase
{
    public function testValidate(): void
    {
        $this->assertTrue(
            UrlValidatorUtil::validate('https://test.com', 'https://test.com')
        );

        $this->assertTrue(
            UrlValidatorUtil::validate('https://test.com/test', 'https://test.com')
        );

        $this->assertTrue(
            UrlValidatorUtil::validate('https://test.com/test', 'https://test.com/test')
        );

        $this->assertFalse(
            UrlValidatorUtil::validate('https://test.com.test', 'https://test.com')
        );

        $this->assertFalse(
            UrlValidatorUtil::validate('https://test.com.test<test', 'https://test.com')
        );

        // Existing RecoveryTest invariants must keep passing:
        $this->assertTrue(
            UrlValidatorUtil::validate('https://my-site.com/', 'https://my-site.com')
        );
        $this->assertTrue(
            UrlValidatorUtil::validate('https://my-site.com#Test', 'https://my-site.com')
        );
        $this->assertTrue(
            UrlValidatorUtil::validate('https://my-site.com/portal', 'https://my-site.com')
        );
        $this->assertTrue(
            UrlValidatorUtil::validate('https://my-site.com/portal/abc123', 'https://my-site.com')
        );
        $this->assertTrue(
            UrlValidatorUtil::validate('https://my-portal.com/#Test', 'https://my-portal.com')
        );
        $this->assertTrue(
            UrlValidatorUtil::validate('https://test.com/test/sub', 'https://test.com/test')
        );

        // Security hardening: block javascript:/non-HTTP(S) schemes, empty siteUrl, port, path-prefix, userinfo, traversal, backslash.
        $this->assertFalse(
            UrlValidatorUtil::validate('javascript:alert(1)', ''),
            'Empty siteUrl must never allow javascript: XSS URLs.'
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('javascript:alert(1)', 'javascript:alert(1)'),
            'Non-HTTP(S) schemes must always be rejected.'
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('data:text/html,<script>alert(1)</script>', ''),
            'data: URLs must always be rejected.'
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('https://test.com:8443/phish', 'https://test.com'),
            'Different port must be rejected.'
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('https://test.com/crm-evil', 'https://test.com/crm'),
            'Path prefix boundary bypass (/crm-evil vs /crm) must be rejected.'
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('https://test.com/crm/../admin', 'https://test.com/crm'),
            'Dot-segment path traversal must be rejected.'
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('https://user@test.com/', 'https://test.com'),
            'Userinfo in URL must be rejected.'
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('https://test.com\\@evil.com', 'https://test.com'),
            'Backslash in URL must be rejected.'
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('http://test.com', 'https://test.com'),
            'Scheme downgrade (http vs https) must be rejected.'
        );
    }
}
