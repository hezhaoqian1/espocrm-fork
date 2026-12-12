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

describe('url fields and email compose security and UX hardening', () => {
    // Exact production pattern from application/Espo/Resources/metadata/app/regExpPatterns.json
    const uriOptionalPattern =
        "([a-zA-Z0-9]+:\\/\\/)?[a-zA-Z0-9%\\.\\/\\?\\:@\\-_=#$!+*\\(\\)',]+\\.([a-zA-Z0-9%&\\.\\/\\?\\:@\\-_=#$!+*\\(\\)',~])*";

    const createMetadataStub = () => ({
        get(path) {
            if (Array.isArray(path) && path[2] === 'uriOptionalProtocol') {
                return uriOptionalPattern;
            }

            return null;
        },
    });

    it('url-multiple accepts percent-encoded URLs, preserves protocol when protocolRequired, allows query URLs with //, rejects unsafe schemes and leading-space XSS, and adds noopener noreferrer', done => {
        Espo.require(['views/fields/url-multiple', 'views/fields/array'], (UrlMultipleFieldView, ArrayFieldView) => {
            const added = [];
            const validationErrors = [];

            const view = Object.create(UrlMultipleFieldView.prototype);
            view.params = {};
            view.optionalProtocol = true;
            view.defaultProtocol = 'https:';
            view.selected = [];
            view.getMetadata = createMetadataStub;
            view.translate = () => 'Invalid URL for {field}';
            view.getLabelText = () => 'Websites';
            view.showValidationMessage = msg => validationErrors.push(msg);

            const superAddSpy = spyOn(ArrayFieldView.prototype, 'addValueFromUi').and.callFake(val => {
                added.push(val);
            });

            // 1. Percent-encoded URLs (spaces & UTF-8 Chinese) & protocol-less URLs with embedded https:// MUST be added.
            view.addValueFromUi('https://example.com/hello%20world');
            view.addValueFromUi('https://example.com/%E6%B5%8B%E8%AF%95');
            view.addValueFromUi('example.com/plain path');
            view.addValueFromUi('example.com:8080/path');
            view.addValueFromUi('example.com/r?u=https://other.com');
            view.addValueFromUi('http://localhost:8080/a');
            view.addValueFromUi('http://[::1]:8080/a');
            view.addValueFromUi('http://user:pass@example.com/a');
            view.addValueFromUi('https://user:pass@[2001:db8::1]:8443/path');

            expect(added).toEqual([
                'https://example.com/hello%20world',
                'https://example.com/%E6%B5%8B%E8%AF%95',
                'example.com/plain%20path',
                'example.com:8080/path',
                'example.com/r?u=https://other.com',
                'http://localhost:8080/a',
                'http://[::1]:8080/a',
                'http://user:pass@example.com/a',
                'https://user:pass@[2001:db8::1]:8443/path',
            ]);

            // 1b. Schemeless host:port with invalid chars or out-of-range port MUST be rejected under optionalProtocol=true.
            expect(view.isValidUrl('example.com:8080/<img src=x>')).toBe(false);
            expect(view.isValidUrl('example.com:999999/bad')).toBe(false);
            const countBeforeBadHostPort = added.length;
            view.addValueFromUi('example.com:999999/bad');
            expect(added.length).toBe(countBeforeBadHostPort);

            // 2. When strip=true AND protocolRequired=true, protocol must NOT be stripped before validation,
            //    and protocol-less host:port MUST be rejected under protocolRequired=true.
            view.params = {strip: true, protocolRequired: true};
            view.optionalProtocol = false;
            const beforeReq = added.length;
            view.addValueFromUi('https://example.com/kept/');
            view.addValueFromUi('example.com:8080/path');
            expect(added.length).toBe(beforeReq + 1);
            expect(added[added.length - 1]).toBe('https://example.com/kept/');

            // 3. Dangerous schemes & control chars MUST be rejected under both optionalProtocol=false and true.
            const dangerousUrls = [
                'javascript://alert(1)',
                'JAVASCRIPT://example.com/%0aalert(1)',
                'javascript:alert(1)',
                'data://text/html;base64,PHNjcmlwdD4=',
                'data:text/html,<script>alert(1)</script>',
                'vbscript://foo',
                'file:///etc/passwd',
                'ftp://example.com/file.txt',
                '//evil.example/path',
                'https://example.com/bad\nline',
            ];

            for (const optionalProtocol of [false, true]) {
                view.params = {protocolRequired: !optionalProtocol};
                view.optionalProtocol = optionalProtocol;
                const countBefore = added.length;

                for (const bad of dangerousUrls) {
                    view.addValueFromUi(bad);
                }

                expect(added.length)
                    .withContext(`optionalProtocol=${optionalProtocol} must reject all dangerous schemes`)
                    .toBe(countBefore);
            }

            // 4. Display & item HTML: safe links (incl. protocol-less URL with embedded https://) get https:// + rel;
            //    legacy unsafe values (incl. leading-space ' javascript:alert(1)//') NEVER emit clickable <a>.
            view.selected = [
                'https://example.com/a',
                'example.org/r?u=https://other.com',
                'javascript://alert(1)',
                ' javascript:alert(1)//',
                ' //evil.example/path',
            ];
            const displayHtml = view.getValueForDisplay();
            const $display = $('<div>').html(displayHtml);
            const $links = $display.find('a');

            expect($links.length).toBe(2);
            expect($links.eq(0).attr('href')).toBe('https://example.com/a');
            expect($links.eq(0).attr('rel')).toBe('noopener noreferrer');
            expect($links.eq(1).attr('href')).toBe('https://example.org/r?u=https://other.com');
            expect($links.eq(1).attr('rel')).toBe('noopener noreferrer');
            expect($display.find('a[href*="javascript:"]').length).toBe(0);
            expect($display.text()).toContain('javascript://alert(1)');
            expect($display.text()).toContain('javascript:alert(1)//');

            spyOn(ArrayFieldView.prototype, 'getItemHtml').and.returnValue(
                '<div class="list-group-item"><span class="text"></span></div>'
            );

            const $safeItem = $(view.getItemHtml('https://example.com/safe'));
            expect($safeItem.find('a').attr('href')).toBe('https://example.com/safe');
            expect($safeItem.find('a').attr('rel')).toBe('noopener noreferrer');

            const $unsafeItem = $(view.getItemHtml(' javascript:alert(1)//'));
            expect($unsafeItem.find('a').length).toBe(0);
            expect($unsafeItem.find('span.text').text()).toBe(' javascript:alert(1)//');

            expect(superAddSpy).toHaveBeenCalled();
            done();
        });
    });

    it('url field validates valid/localhost/IPv6/query-embedded URLs, rejects unsafe/leading-space/missing-protocol when required, and suppresses unsafe getUrl()', done => {
        Espo.require(['views/fields/url'], UrlFieldView => {
            const view = Object.create(UrlFieldView.prototype);
            view.name = 'website';
            view.params = {};
            view.optionalProtocol = true;
            view.defaultProtocol = 'https:';
            view.getMetadata = createMetadataStub;

            const setVal = val => {
                view.model = {get: key => (key === 'website' ? val : null)};
            };

            const validUrls = [
                ['https://example.com/path?a=1#h', 'https://example.com/path?a=1#h'],
                ['http://example.com:8080/x', 'http://example.com:8080/x'],
                ['http://localhost:8080/a', 'http://localhost:8080/a'],
                ['http://[::1]:8080/a', 'http://[::1]:8080/a'],
                ['http://user:pass@example.com/a', 'http://user:pass@example.com/a'],
                ['https://user:pass@[2001:db8::1]:8443/path', 'https://user:pass@[2001:db8::1]:8443/path'],
                ['example.com/path', 'https://example.com/path'],
                ['example.com:8080/path', 'https://example.com:8080/path'],
                ['example.com/r?u=https://other.com', 'https://example.com/r?u=https://other.com'],
                ['web.archive.org/web/2026/https://example.com', 'https://web.archive.org/web/2026/https://example.com'],
            ];

            for (const [input, expectedHref] of validUrls) {
                setVal(input);
                view.optionalProtocol = true;
                expect(view.isValid(input)).withContext(`valid URL ${input}`).toBe(true);
                expect(view.getUrl()).withContext(`getUrl for ${input}`).toBe(expectedHref);
            }

            // parse() must preserve IPv6 brackets even when userinfo@ is present.
            expect(view.parse('https://user:pass@[2001:db8::1]:8443/path'))
                .toBe('https://user:pass@[2001:db8::1]:8443/path');

            // Schemeless host:port with invalid chars or invalid port MUST fail under optionalProtocol=true.
            view.optionalProtocol = true;
            expect(view.isValid('example.com:8080/<img src=x>')).toBe(false);
            expect(view.isValid('example.com:999999/bad')).toBe(false);

            // Under protocolRequired (optionalProtocol=false), host:port without http(s):// MUST fail.
            view.optionalProtocol = false;
            expect(view.isValid('example.com:8080/path')).toBe(false);
            expect(view.isValid('example.com/path')).toBe(false);
            expect(view.isValid('https://example.com:8080/path')).toBe(true);

            const unsafeUrls = [
                'javascript://alert(1)',
                'javascript:alert(1)',
                ' javascript:alert(1)//',
                ' //evil.example/path',
                'data://text/html;base64,PHNjcmlwdD4=',
                'data:text/html,hi',
                'vbscript://foo',
                'file:///etc/passwd',
                'ftp://example.com/a',
                '//evil.example/path',
                'https://example.com/a\r\nb',
            ];

            for (const bad of unsafeUrls) {
                setVal(bad);
                view.optionalProtocol = true;
                expect(view.isValid(bad)).withContext(`optionalProtocol=true reject ${bad}`).toBe(false);
                view.optionalProtocol = false;
                expect(view.isValid(bad)).withContext(`optionalProtocol=false reject ${bad}`).toBe(false);
                expect(view.getUrl()).withContext(`getUrl must suppress unsafe ${bad}`).toBe('');
            }

            done();
        });
    });

    it('email compose plainToHtml escapes HTML and attachment entryPoints, and htmlToPlain/signature parse inertly while preserving leading whitespace and stripping in-body style/script/link', done => {
        Espo.require(['views/email/record/compose'], ComposeView => {
            const view = Object.create(ComposeView.prototype);
            view.getHelper = () => ({
                escapeString: str => String(str)
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;'),
            });

            // 1. plainToHtml must escape raw HTML and neutralize ?entryPoint=attachment.
            const html = view.plainToHtml('<img src=x onerror=alert(1)>\nSee ?entryPoint=attachment&id=123');
            expect(html).not.toContain('<img');
            expect(html).toContain('&lt;img src=x onerror=alert(1)&gt;');
            expect(html).toContain('?entryPoint=%61ttachment&amp;id=123');
            expect(html).toContain('<br>');

            // 2. htmlToPlain preserves leading newlines/spaces, handles null/empty, and strips in-body style/script/link[rel=stylesheet].
            expect(view.htmlToPlain(null)).toBe('');
            expect(view.htmlToPlain('')).toBe('');
            expect(view.htmlToPlain('<br><br>')).toBe('\n\n');
            expect(view.htmlToPlain('  Hello\n  World')).toBe('  Hello\n  World');

            window.__espoComposeXss = false;
            const plain = view.htmlToPlain(
                '<p>Hello</p>' +
                '<style>.a{color:red}</style>' +
                '<link rel="stylesheet" href="data:text/css,body{}">' +
                '<script>window.__espoComposeXss = true;</script>' +
                '<img src="data:image/gif;base64,invalid" onerror="window.__espoComposeXss = true">' +
                'World'
            );

            expect(plain).not.toContain('.a{color:red}');
            expect(plain).not.toContain('__espoComposeXss');
            expect(plain).toBe('Hello\n\nWorld');

            // 3. getPlainTextSignature preserves leading <br> newline and parses inertly without executing onerror.
            view.getPreferences = () => ({
                get: () => '<br><img src="data:image/gif;base64,invalid" onerror="window.__espoComposeXss = true">Best<br>Regards',
            });
            const sigPlain = view.getPlainTextSignature();
            expect(sigPlain).toBe('\nBest\nRegards');

            // Wait a macrotask so any active-document async onerror would have fired if inert parsing were broken.
            setTimeout(() => {
                expect(window.__espoComposeXss).toBe(false);
                delete window.__espoComposeXss;
                done();
            }, 50);
        });
    });

    it('wysiwyg htmlToPlain parses inertly without firing img onerror and strips style/script/link while preserving anchors and quotes', done => {
        Espo.require(['views/fields/wysiwyg'], WysiwygFieldView => {
            const view = Object.create(WysiwygFieldView.prototype);

            window.__espoWysiwygPlainXss = false;
            const plain = view.htmlToPlain(
                '<p>Hello <a href="https://example.com">Example</a></p>' +
                '<svg><a href="https://svg.example/x">SvgLink</a></svg>' +
                '<style>.hide{display:none}</style>' +
                '<link rel="stylesheet" href="data:text/css,body{}">' +
                '<script>window.__espoWysiwygPlainXss = true;</script>' +
                '<img src="data:image/gif;base64,invalid" onerror="window.__espoWysiwygPlainXss = true">' +
                '<blockquote>Quoted line</blockquote>'
            );

            expect(plain).toContain('Hello Example (https://example.com/)');
            expect(plain).toContain('SvgLink');
            expect(plain).not.toContain('[object SVGAnimatedString]');
            expect(plain).toContain('> Quoted line');
            expect(plain).not.toContain('.hide{display:none}');
            expect(plain).not.toContain('__espoWysiwygPlainXss');

            setTimeout(() => {
                expect(window.__espoWysiwygPlainXss).toBe(false);
                delete window.__espoWysiwygPlainXss;
                done();
            }, 50);
        });
    });

    it('wysiwyg htmlToPlain handles empty/missing href, hash anchors, and relative URLs without emitting () or about:blank', done => {
        Espo.require(['views/fields/wysiwyg'], WysiwygFieldView => {
            const view = Object.create(WysiwygFieldView.prototype);

            expect(view.htmlToPlain('<a name="sec">Title</a>')).toBe('Title');
            expect(view.htmlToPlain('<a href="">Click</a>')).toBe('Click');
            expect(view.htmlToPlain('<a href="   ">Spaced</a>')).toBe('Spaced');
            expect(view.htmlToPlain('<a href="#top">Back</a>')).toBe('Back (#top)');
            expect(view.htmlToPlain('<a href="#top">#top</a>')).toBe('#top');

            const relativePlain = view.htmlToPlain('<a href="/docs">Docs</a>');
            const expectedDocsUrl = new URL('/docs', document.baseURI).href;
            expect(relativePlain).toBe(`Docs (${expectedDocsUrl})`);
            expect(relativePlain).not.toContain('about:blank');

            expect(view.htmlToPlain('<a href="https://example.com">Example</a>'))
                .toBe('Example (https://example.com/)');
            expect(view.htmlToPlain('<a href="https://example.com/">https://example.com/</a>'))
                .toBe('https://example.com/');
            expect(view.htmlToPlain('<a href="http://[invalid">Broken</a>'))
                .toBe('Broken (http://[invalid)');
            expect(view.htmlToPlain('<svg><a href="https://svg.example/x">SvgLink</a></svg>'))
                .toBe('SvgLink');

            done();
        });
    });

    it('url and url-multiple reject malformed digit-prefixed host/port inputs via new URL() under optionalProtocol=true while preserving valid URLs', done => {
        Espo.require(['views/fields/url', 'views/fields/url-multiple', 'views/fields/array'], (
            UrlFieldView,
            UrlMultipleFieldView,
            ArrayFieldView
        ) => {
            const urlView = Object.create(UrlFieldView.prototype);
            urlView.name = 'website';
            urlView.params = {};
            urlView.optionalProtocol = true;
            urlView.defaultProtocol = 'https:';
            urlView.getMetadata = createMetadataStub;

            const multiView = Object.create(UrlMultipleFieldView.prototype);
            multiView.params = {};
            multiView.optionalProtocol = true;
            multiView.defaultProtocol = 'https:';
            multiView.selected = [];
            multiView.getMetadata = createMetadataStub;
            multiView.translate = () => 'Invalid URL for {field}';
            multiView.getLabelText = () => 'Websites';
            multiView.showValidationMessage = () => {};

            const added = [];
            spyOn(ArrayFieldView.prototype, 'addValueFromUi').and.callFake(val => added.push(val));

            const invalidInputs = [
                '127.0.0.1:abc',
                '127.0.0.1:80:90',
                '1foo:bar.baz',
                '127.0.0.1:999999/bad',
                '1foo://bar.com',
                'example.com/has space',
            ];

            for (const bad of invalidInputs) {
                expect(urlView.isValid(bad))
                    .withContext(`UrlFieldView.isValid must reject ${bad}`)
                    .toBe(false);
                expect(multiView.isValidUrl(bad))
                    .withContext(`UrlMultipleFieldView.isValidUrl must reject ${bad}`)
                    .toBe(false);
            }

            for (const bad of ['127.0.0.1:abc', '127.0.0.1:80:90', '1foo:bar.baz', '1foo://bar.com']) {
                multiView.addValueFromUi(bad);
            }

            expect(added).toEqual([]);

            const validInputs = [
                'example.com/path',
                'example.com:8080/path',
                '127.0.0.1:8080/path',
                '127.0.0.1/path',
                'example.com/r?u=https://other.com',
                'web.archive.org/web/2026/https://example.com',
                'http://[::1]:8080/a',
                'https://user:pass@[2001:db8::1]:8443/path',
                'https://example.com/hello%20world',
                'https://example.com/%E6%B5%8B%E8%AF%95',
            ];

            for (const good of validInputs) {
                expect(urlView.isValid(good))
                    .withContext(`UrlFieldView.isValid must accept ${good}`)
                    .toBe(true);
                expect(multiView.isValidUrl(good))
                    .withContext(`UrlMultipleFieldView.isValidUrl must accept ${good}`)
                    .toBe(true);
            }

            done();
        });
    });
});
