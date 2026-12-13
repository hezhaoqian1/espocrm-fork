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

describe('email body, mailto, insert-field, and field views security and UX hardening', () => {
    const escapeHtml = str => String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');

    it('email body processQuotePart parses HTML inertly, strips style and link[rel~=stylesheet], and escapes multiline insert-field pasteHTML', done => {
        Espo.require(['views/email/fields/body'], EmailBodyFieldView => {
            const view = Object.create(EmailBodyFieldView.prototype);
            view.element = document.createElement('div');
            view.getHelper = () => ({escapeString: escapeHtml});

            // 1. processQuotePart MUST parse in an inert document (no active-document img onerror)
            //    and MUST strip <style> as well as <link rel="stylesheet"> (case-insensitive & space-separated rel tokens)
            //    from both the visible body and the captured replyPart.
            window.__espoBodyQuoteXss = false;

            const rawHtml =
                '<p>Visible reply</p>' +
                '<link rel="stylesheet" href="data:text/css,body{background:red}">' +
                '<img src="data:image/gif;base64,invalid" onerror="window.__espoBodyQuoteXss = true">' +
                '<div data-quote-start="true">' +
                    '<style>.evil { display: none; }</style>' +
                    '<link rel="stylesheet" href="https://evil.example/a.css">' +
                    '<link rel="STYLESHEET" href="https://evil.example/b.css">' +
                    '<link rel="alternate stylesheet" href="https://evil.example/c.css">' +
                    '<img src="data:image/gif;base64,invalid" onerror="window.__espoBodyQuoteXss = true">' +
                    '<blockquote>Original message</blockquote>' +
                '</div>';

            const resultHtml = view.processQuotePart(rawHtml, true);

            expect(resultHtml).toContain('<p>Visible reply</p>');
            expect(resultHtml).not.toContain('stylesheet');
            expect(resultHtml).not.toContain('<link');
            expect(resultHtml).not.toContain('<style');

            expect(view.replyPart).toBeDefined();
            expect(view.replyPart).toContain('Original message');
            expect(view.replyPart).not.toContain('<style');
            expect(view.replyPart).not.toContain('<link');
            expect(view.replyPart).not.toContain('evil.example');

            // 1b. <style data-quote-start="true"> or <link rel="stylesheet" data-quote-start="true">
            //     MUST NOT leak detached style/link nodes into replyPart or host DOM.
            view.replyPart = '';
            const styleQuoteHtml =
                '<p>Hi</p><style data-quote-start="true">body{display:none}</style>';
            const styleQuoteResult = view.processQuotePart(styleQuoteHtml, true);
            expect(styleQuoteResult).toContain('<p>Hi</p>');
            expect(styleQuoteResult).not.toContain('<style');
            expect(view.replyPart).not.toContain('<style');
            expect(view.replyPart).not.toContain('display:none');

            view.replyPart = '';
            const linkQuoteHtml =
                '<p>Hi</p><link rel="stylesheet" data-quote-start="true" href="https://evil.example/q.css">';
            const linkQuoteResult = view.processQuotePart(linkQuoteHtml, true);
            expect(linkQuoteResult).not.toContain('<link');
            expect(view.replyPart).not.toContain('<link');
            expect(view.replyPart).not.toContain('evil.example');

            // 2. showInsertFieldModal multiline insert MUST HTML-escape inserted text before summernote pasteHTML.
            const summernoteCalls = [];
            let insertCallback = null;

            const modalViewStub = {
                render() {},
            };

            view.model = {
                get: key => ({to: 'alice@example.com', parentId: '1', parentType: 'Contact'}[key] || null),
            };
            view.$summernote = {
                summernote(cmd, payload) {
                    summernoteCalls.push({cmd, payload});
                },
            };
            view.createView = (_name, _viewName, _opts, cb) => {
                cb(modalViewStub);
            };
            view.listenToOnce = (_obj, event, cb) => {
                if (event === 'insert') {
                    insertCallback = cb;
                }
            };
            view.clearView = () => {};

            const origNotifyWait = Espo.Ui.notifyWait;
            const origNotify = Espo.Ui.notify;
            Espo.Ui.notifyWait = () => {};
            Espo.Ui.notify = () => {};

            try {
                view.showInsertFieldModal();
                expect(typeof insertCallback).toBe('function');

                insertCallback('AT&T\n<img src=x onerror=alert(1)>');
            } finally {
                Espo.Ui.notifyWait = origNotifyWait;
                Espo.Ui.notify = origNotify;
            }

            expect(summernoteCalls.length).toBe(1);
            expect(summernoteCalls[0].cmd).toBe('editor.pasteHTML');
            expect(summernoteCalls[0].payload).not.toContain('<img');
            expect(summernoteCalls[0].payload).toBe('<p>AT&amp;T<br>&lt;img src=x onerror=alert(1)&gt;</p>');

            setTimeout(() => {
                expect(window.__espoBodyQuoteXss).toBe(false);
                delete window.__espoBodyQuoteXss;
                done();
            }, 50);
        });
    });

    it('mailto helper encodes recipient addresses against header injection and parses HTML inertly while stripping script/style/link[rel~=stylesheet]', done => {
        Espo.require(['helpers/misc/mailto'], MailtoHelper => {
            const helper = Object.create(MailtoHelper.prototype);
            helper.config = {get: () => null};

            // 1. Recipient injection via ?, &, #, CRLF in attributes.to MUST be encoded, while normal addresses stay intact.
            const normalLink = helper.composeLink({
                to: 'alice@example.com; bob@example.com',
                name: 'Hello',
            });
            expect(normalLink).toBe('mailto:alice@example.com,bob@example.com?subject=Hello');

            const injectedLink = helper.composeLink({
                to: 'victim@example.com?bcc=attacker@evil.com&body=phish',
                name: 'Test',
            });
            expect(injectedLink.startsWith('mailto:victim@example.com%3Fbcc%3Dattacker@evil.com%26body%3Dphish?')).toBe(true);
            expect(injectedLink.indexOf('?')).toBe(injectedLink.lastIndexOf('?'));

            // 2. htmlToPlain MUST parse inertly without firing img onerror and MUST strip script/style/link[rel=stylesheet].
            window.__espoMailtoXss = false;

            const plain = helper.htmlToPlain(
                '<p>Hello<br>World</p>' +
                '<style>.hide{display:none}</style>' +
                '<link rel="stylesheet" href="https://evil.example/s.css">' +
                '<script>window.__espoMailtoXss = true;</script>' +
                '<img src="data:image/gif;base64,invalid" onerror="window.__espoMailtoXss = true">' +
                'End'
            );

            expect(plain).not.toContain('.hide');
            expect(plain).not.toContain('__espoMailtoXss');
            expect(plain).toContain('Hello\nWorld');
            expect(plain).toContain('End');

            setTimeout(() => {
                expect(window.__espoMailtoXss).toBe(false);
                delete window.__espoMailtoXss;
                done();
            }, 50);
        });
    });

    it('insert-field modal handles string arrays without crashing, skips non-string arrays and fileId, and preserves plain-text entities without double-encoding', done => {
        Espo.require(['views/email/modals/insert-field', 'view-helper'], (InsertFieldModalView, ViewHelper) => {
            const viewHelper = Object.create(ViewHelper.prototype);
            const view = Object.create(InsertFieldModalView.prototype);
            view.getHelper = () => viewHelper;
            view.fieldLanguage = {
                translateAttribute: (_scope, attr) => attr,
            };
            view.getFieldManager = () => ({
                getEntityTypeFieldList: () => ['attachmentFile', 'tags', 'company', 'description'],
            });
            view.getMetadata = () => ({
                get: path => {
                    if (path[3] === 'attachmentFile') {
                        return 'file';
                    }

                    return 'varchar';
                },
            });

            let result;

            expect(() => {
                result = view.prepareDisplayValueList('Contact', {
                    attachmentFileId: 'internal-file-id-123',
                    tags: ['VIP', 'Partner'],
                    badArray: [1, 2, 3],
                    company: 'AT&T',
                    description: 'Line 1 & Co<br />\nLine 2 < 3',
                });
            }).not.toThrow();

            const byName = Object.fromEntries((result || []).map(item => [item.name, item]));

            expect(byName.attachmentFileId).toBeUndefined();
            expect(byName.badArray).toBeUndefined();
            expect(byName.tags && byName.tags.value).toBe('VIP, Partner');
            expect(byName.company && byName.company.value).toBe('AT&T');
            expect(byName.company && byName.company.valuePreview).toBe('AT&T');
            expect(byName.description && byName.description.value).toBe('Line 1 & Co\nLine 2 < 3');
            expect(byName.description && byName.description.valuePreview).toBe('Line 1 & Co Line 2 < 3');

            done();
        });
    });

    it('email field validators anchor end-of-string to reject trailing XSS/injection payloads', done => {
        Espo.require([
            'views/fields/email',
            'views/fields/email-address',
            'views/email/fields/from-address-varchar',
        ], (EmailFieldView, EmailAddressFieldView, EmailFromAddressVarchar) => {
            const invalidTrailing = [
                'user@example.com<script>alert(1)</script>',
                'user@example.com?bcc=evil@attacker.com',
                'user@example.com trailing text',
                'user@example.com@evil.com',
                'user@example.com\nBcc: evil@attacker.com',
            ];

            // 1. views/fields/email (validateEmailData)
            const emailView = Object.create(EmailFieldView.prototype);
            emailView.name = 'emailAddress';
            emailView.dataFieldName = 'emailAddressData';
            emailView.erasedPlaceholder = 'ERASED:';
            emailView.translate = () => 'Invalid {field}';
            emailView.getLabelText = () => 'Email';
            emailView.reRender = () => {};
            emailView.showValidationMessage = () => {};

            emailView.model = {get: () => [{emailAddress: 'valid.user+tag@sub.example.co.uk'}]};
            expect(emailView.validateEmailData()).toBe(false);

            for (const bad of invalidTrailing) {
                emailView.model = {get: () => [{emailAddress: bad}]};
                expect(emailView.validateEmailData())
                    .withContext(`EmailFieldView must reject ${bad}`)
                    .toBe(true);
            }

            // 2. views/fields/email-address (validateEmailAddress)
            const emailAddrView = new EmailAddressFieldView({name: 'emailAddress'});
            emailAddrView.translate = () => 'Invalid {field}';
            emailAddrView.getLabelText = () => 'Email';
            emailAddrView.showValidationMessage = () => {};

            emailAddrView.model = {get: () => 'valid.user+tag@example.com'};
            expect(emailAddrView.validateEmailAddress()).toBe(false);

            for (const bad of invalidTrailing) {
                emailAddrView.model = {get: () => bad};
                expect(emailAddrView.validateEmailAddress())
                    .withContext(`EmailAddressFieldView must reject ${bad}`)
                    .toBe(true);
            }

            // 3. views/email/fields/from-address-varchar (validateEmail)
            const fromView = new EmailFromAddressVarchar({name: 'from'});
            fromView.erasedPlaceholder = 'ERASED:';
            fromView.translate = () => 'Invalid {field}';
            fromView.getLabelText = () => 'From';
            fromView.showValidationMessage = () => {};

            fromView.model = {get: () => 'valid.user+tag@example.com'};
            expect(fromView.validateEmail()).toBeFalsy();

            for (const bad of invalidTrailing) {
                fromView.model = {get: () => bad};
                expect(fromView.validateEmail())
                    .withContext(`EmailFromAddressVarchar must reject ${bad}`)
                    .toBe(true);
            }

            done();
        });
    });

    it('email address varchar deleteAddressHtml resists CSS selector injection and from-address Create EmailFilter encodes query params', done => {
        Espo.require([
            'views/email/fields/email-address-varchar',
            'views/email/fields/from-address-varchar',
        ], (EmailAddressVarcharFieldView, EmailFromAddressVarchar) => {
            // 1. deleteAddressHtml must not throw or delete unrelated items when address contains CSS selector metacharacters.
            const addrView = Object.create(EmailAddressVarcharFieldView.prototype);
            const $root = $('<div>');
            const maliciousAddr = '"], .list-group-item, [x="';
            const $keep = $('<div class="list-group-item">').attr('data-address', 'keep@example.com');
            const $remove = $('<div class="list-group-item">').attr('data-address', maliciousAddr);
            $root.append($keep, $remove);
            addrView.$el = $root;

            expect(() => addrView.deleteAddressHtml(maliciousAddr)).not.toThrow();
            expect($root.find('.list-group-item').length).toBe(1);
            expect($root.find('.list-group-item').attr('data-address')).toBe('keep@example.com');

            // 2. from-address-varchar getCreateHtml MUST use encodeURIComponent for from and returnUrl.
            const fromView = Object.create(EmailFromAddressVarchar.prototype);
            fromView.name = 'from';
            fromView.getAcl = () => ({
                check: (scope, action) => scope === 'EmailFilter' && action === 'create',
            });
            fromView.getRouter = () => ({
                getCurrentUrl: () => 'Email/view/123?tab=1&foo=bar#top',
            });
            fromView.translate = label => label;

            const html = fromView.getCreateHtml('alice+tag&x=1@example.com');
            const $dom = $('<div>').html(html);
            const href = $dom.find('a[href^="#EmailFilter/create"]').attr('href');

            expect(href).toBe(
                '#EmailFilter/create?from=' +
                encodeURIComponent('alice+tag&x=1@example.com') +
                '&returnUrl=' +
                encodeURIComponent('Email/view/123?tab=1&foo=bar#top')
            );

            done();
        });
    });

    it('text field setupSearch passes select value (not select.type) to handleSearchType', done => {
        Espo.require(['views/fields/text'], TextFieldView => {
            const view = Object.create(TextFieldView.prototype);
            let capturedChangeHandler = null;
            const receivedTypes = [];

            view.addHandler = (event, selector, handler) => {
                if (event === 'change' && selector === 'select.search-type') {
                    capturedChangeHandler = handler;
                }
            };
            view.handleSearchType = type => {
                receivedTypes.push(type);
            };

            view.setupSearch();
            expect(typeof capturedChangeHandler).toBe('function');

            const select = document.createElement('select');
            const optEmpty = document.createElement('option');
            optEmpty.value = 'isEmpty';
            const optContains = document.createElement('option');
            optContains.value = 'contains';
            select.append(optEmpty, optContains);

            select.value = 'isEmpty';
            capturedChangeHandler({}, select);

            select.value = 'contains';
            capturedChangeHandler({}, select);

            expect(receivedTypes).toEqual(['isEmpty', 'contains']);

            done();
        });
    });

    it('email body processQuotePart strips script/style/link even without quote blocks and preserves empty-input fast path', done => {
        Espo.require(['views/email/fields/body'], EmailBodyFieldView => {
            const view = Object.create(EmailBodyFieldView.prototype);
            view.element = document.createElement('div');

            expect(view.processQuotePart('', true)).toBe('');
            expect(view.processQuotePart(null, false)).toBeNull();

            window.__espoNoQuoteXss = false;
            const noQuoteHtml =
                '<p>Hello</p>' +
                '<script>window.__espoNoQuoteXss = true;</script>' +
                '<style>body{display:none}</style>' +
                '<link rel="stylesheet" href="https://evil.example/a.css">' +
                '<link rel="alternate STYLESHEET" href="https://evil.example/b.css">';

            for (const isEdit of [true, false]) {
                view.replyPart = undefined;
                const cleaned = view.processQuotePart(noQuoteHtml, isEdit);

                expect(cleaned).withContext(`isEdit=${isEdit}`).toContain('<p>Hello</p>');
                expect(cleaned).withContext(`isEdit=${isEdit}`).not.toContain('<script');
                expect(cleaned).withContext(`isEdit=${isEdit}`).not.toContain('<style');
                expect(cleaned).withContext(`isEdit=${isEdit}`).not.toContain('<link');
                expect(cleaned).withContext(`isEdit=${isEdit}`).not.toContain('display:none');
                expect(cleaned).withContext(`isEdit=${isEdit}`).not.toContain('evil.example');
                expect(cleaned).withContext(`isEdit=${isEdit}`).not.toContain('__espoNoQuoteXss');
                expect(view.replyPart).toBeUndefined();
            }

            // Quote block containing <script> must also strip <script> from both visible body and replyPart.
            view.replyPart = undefined;
            const quotedWithScript =
                '<p>Reply</p>' +
                '<script>window.__espoNoQuoteXss = true;</script>' +
                '<div data-quote-start="true">' +
                    '<script>alert(1)</script>' +
                    '<blockquote>Old</blockquote>' +
                '</div>';
            const cleanedQuoted = view.processQuotePart(quotedWithScript, true);

            expect(cleanedQuoted).toContain('<p>Reply</p>');
            expect(cleanedQuoted).not.toContain('<script');
            expect(cleanedQuoted).not.toContain('__espoNoQuoteXss');
            expect(view.replyPart).toContain('Old');
            expect(view.replyPart).not.toContain('<script');
            expect(view.replyPart).not.toContain('alert(1)');

            // <script data-quote-start="true"> must not leak into replyPart.
            view.replyPart = undefined;
            const scriptQuote = '<p>Hi</p><script data-quote-start="true">alert(1)</script>';
            const cleanedScriptQuote = view.processQuotePart(scriptQuote, true);

            expect(cleanedScriptQuote).toContain('<p>Hi</p>');
            expect(cleanedScriptQuote).not.toContain('<script');
            expect(view.replyPart).toBeUndefined();

            expect(window.__espoNoQuoteXss).toBe(false);
            delete window.__espoNoQuoteXss;
            done();
        });
    });

    it('mailto helper trims and filters empty cc/bcc segments and converts HTML to plain text at DOM node level', done => {
        Espo.require(['helpers/misc/mailto'], MailtoHelper => {
            const helper = Object.create(MailtoHelper.prototype);
            helper.config = {
                get: key => (key === 'outboundEmailBccAddress' ? ' archive@example.com ; ' : null),
            };

            const link = helper.composeLink({
                to: ' a@example.com ; ; b@example.com ',
                cc: ' cc1@example.com ; ; cc2@example.com ; ',
                bcc: ' ; bcc1@example.com ; ',
            });

            expect(link).toBe(
                'mailto:a@example.com,b@example.com' +
                '?cc=' + encodeURIComponent('cc1@example.com,cc2@example.com') +
                '&bcc=' + encodeURIComponent('archive@example.com,bcc1@example.com')
            );

            helper.config = {get: () => ' ; '};
            const emptyCcBccLink = helper.composeLink({
                to: 'only@example.com',
                cc: ' ; ; ',
                bcc: ' ; ',
            });
            expect(emptyCcBccLink).toBe('mailto:only@example.com');

            // DOM-level htmlToPlain: handles <div>, <p>, <br> newlines cleanly without breaking attribute boundaries or script/style tags.
            expect(helper.htmlToPlain('<div>Line 1</div><div>Line 2</div>')).toBe('Line 1\nLine 2\n');
            expect(helper.htmlToPlain('Intro<div>Line 1</div><p>Para<br>Next</p>End'))
                .toBe('Intro\nLine 1\nPara\nNext\n\nEnd');
            expect(helper.htmlToPlain('<span title=foo<br>>Bar</span>')).toBe('>Bar');
            expect(helper.htmlToPlain(
                '<script>const s = "</p><br>"; window.__espoMailtoDomXss = true;</script>' +
                '<style>/* <br></p> */.x{color:red}</style>' +
                '<link rel="stylesheet" href="https://evil.example/x.css">' +
                '<p>Safe</p>'
            )).toBe('Safe\n\n');

            done();
        });
    });
});
