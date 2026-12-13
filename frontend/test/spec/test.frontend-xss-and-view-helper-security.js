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

describe('frontend DOM XSS, notification SSTI, ViewHelper, and Summernote Ace Code View hardening', () => {
    it('views/list getHeader appends primaryFilter as text (not raw HTML) while preserving icon and normal filter labels', done => {
        Espo.require(['views/list', 'views/main'], (ListView, MainView) => {
            window.__espoListFilterXss = false;

            const makeListView = primaryFilter => {
                const view = Object.create(ListView.prototype);

                view._fromAdmin = false;
                view.scope = 'Account';
                view.entityType = 'Account';
                view._primaryFilter = primaryFilter;
                view.getLanguage = () => ({
                    translate: key => (key === 'Account' ? 'Accounts' : key),
                });
                // Match real Language.translate: returns raw key when no translation exists.
                view.translate = key => (key === 'open' ? 'Open' : key);
                view.getHeaderIconHtml = () => '<span class="color-icon fas fa-square"></span>';
                view.buildHeaderHtml = MainView.prototype.buildHeaderHtml;

                return view;
            };

            const xssPayload = '<img src="data:image/gif;base64,invalid" onerror="window.__espoListFilterXss = true">';
            const xssView = makeListView(xssPayload);
            const xssHeaderHtml = xssView.getHeader();
            const $xssDom = $('<div>').html(xssHeaderHtml);

            expect($xssDom.find('img').length).toBe(0);
            expect($xssDom.find('.color-icon').length).toBe(1);
            expect($xssDom.text()).toBe('Accounts · ' + xssPayload);

            // Benign preset filter continues to render cleanly with middle dot separator.
            const normalView = makeListView('open');
            const $normalDom = $('<div>').html(normalView.getHeader());

            expect($normalDom.find('.color-icon').length).toBe(1);
            expect($normalDom.text()).toBe('Accounts · Open');

            setTimeout(() => {
                expect(window.__espoListFilterXss).toBe(false);
                delete window.__espoListFilterXss;
                done();
            }, 50);
        });
    });

    it('views/header adjustFontSize passes plain text (not raw HTML content) to Espo.Ui.popover on touchstart', done => {
        Espo.require(['views/header', 'ui'], (HeaderView, Ui) => {
            const payload = '<img src="data:image/gif;base64,invalid" onerror="window.__espoHeaderPopoverXss = true"> & Co';
            const $root = $('<div>').css({position: 'absolute', left: '-9999px', top: '0'});
            const $breadcrumbs = $('<div class="header-breadcrumbs">').css({
                width: '40px',
                display: 'block',
                overflow: 'hidden',
            });
            const $title = $('<span class="title">')
                .css({display: 'inline-block', width: '240px'})
                .text(payload);

            $breadcrumbs.append($title);
            $root.append($breadcrumbs);
            $(document.body).append($root);

            const view = Object.create(HeaderView.prototype);
            view.$el = $root;
            view.$headerBreadcrumps = $breadcrumbs;
            view._titleIsInitiated = false;
            view.cid = 'header-xss-test';
            view.once = () => {};
            view.off = () => {};
            view.on = () => {};

            const origEspoUi = Espo.Ui;
            const origFnPopover = $.fn.popover;
            const popoverInitCalls = [];
            const popoverToggleCalls = [];

            Espo.Ui = Ui;
            const uiPopoverSpy = spyOn(Espo.Ui, 'popover').and.callThrough();

            $.fn.popover = function (arg) {
                if (typeof arg === 'object' && arg !== null) {
                    popoverInitCalls.push(arg);
                } else {
                    popoverToggleCalls.push(arg);
                }

                return this;
            };

            try {
                view.adjustFontSize(8);
                expect($breadcrumbs.hasClass('overlapped')).toBe(true);
                expect($title.attr('title')).toBe(payload);

                $title.trigger('touchstart');

                expect(uiPopoverSpy).toHaveBeenCalledTimes(1);
                const passedOptions = uiPopoverSpy.calls.mostRecent().args[1];

                expect(passedOptions.content).toBeUndefined();
                expect(passedOptions.text).toBe(payload);
                expect(passedOptions.noToggleInit).toBe(true);

                expect(popoverInitCalls.length).toBe(1);
                expect(popoverInitCalls[0].html).toBe(true);

                const $renderedPopover = $('<div>').html(popoverInitCalls[0].content);
                expect($renderedPopover.find('img').length).toBe(0);
                expect($renderedPopover.text()).toBe(payload);
                expect(popoverToggleCalls).toEqual(['toggle']);
            } finally {
                $.fn.popover = origFnPopover;
                Espo.Ui = origEspoUi;
                $root.remove();
            }

            done();
        });
    });

    it('views/notification/items/message neutralizes Handlebars template injection after DOMPurify while preserving placeholders and markdown', done => {
        Espo.require([
            'views/notification/items/message',
            'views/notification/items/base',
            'views/stream/message',
            'view-helper',
            'dompurify',
            'handlebars',
        ], (MessageNotificationItemView, BaseNotificationItemView, MessageStreamView, ViewHelper, DOMPurify, Handlebars) => {
            DOMPurify.removeAllHooks();
            const viewHelper = new ViewHelper();
            viewHelper.language = {
                translate: label => label,
                translatePath: path => path,
            };

            const renderNotificationMessage = (messageRaw, extraData = {}) => {
                const view = Object.create(MessageNotificationItemView.prototype);
                const createdViews = [];

                view.messageData = {};
                view.model = {
                    get: key => {
                        if (key === 'message') {
                            return messageRaw;
                        }
                        if (key === 'data') {
                            return {
                                userId: 'u1',
                                userName: 'Alice',
                                entityType: 'Account',
                                entityId: 'a1',
                                entityName: 'Acme Corp',
                                ...extraData,
                            };
                        }

                        return null;
                    },
                };
                view.getHelper = () => viewHelper;
                view.translate = s => s;
                view.getPreferences = () => ({get: () => 'en_US'});
                view.getConfig = () => ({get: () => 'en_US'});
                view.addActionHandler = () => {};
                view.createMessage = BaseNotificationItemView.prototype.createMessage;
                view.createView = (name, viewName, opts) => {
                    createdViews.push({name, viewName, options: opts});
                };

                view.setup();

                expect(createdViews.length).toBe(1);
                const streamView = Object.create(MessageStreamView.prototype);
                streamView.options = createdViews[0].options;
                streamView.getHelper = () => viewHelper;
                streamView.setup();

                const compiled = Handlebars.compile(streamView.templateContent);

                return compiled(streamView.data());
            };

            // 1. {{img ...}} helper injection MUST NOT execute.
            const imgAttackHtml = renderNotificationMessage('{{img "x\\" onerror=\\"window.__espoNotifXss=1"}}');
            const $imgAttack = $('<div>').html(imgAttackHtml);
            expect($imgAttack.find('img').length).toBe(0);
            expect($imgAttack.text()).toContain('{{img');

            // 2. {{button ... html="..."}} helper injection MUST NOT execute.
            const btnAttackHtml = renderNotificationMessage('{{button "pwn" html="<img src=x onerror=alert(1)>"}}');
            const $btnAttack = $('<div>').html(btnAttackHtml);
            expect($btnAttack.find('button').length).toBe(0);
            expect($btnAttack.find('img').length).toBe(0);
            expect($btnAttack.text()).toContain('{{button');

            // 3. Unbalanced {{ MUST NOT crash Handlebars compilation.
            expect(() => {
                const unbalancedHtml = renderNotificationMessage('Hello {{unclosed expression');
                expect($('<div>').html(unbalancedHtml).text()).toContain('Hello {{unclosed expression');
            }).not.toThrow();

            // 4. HTML-comment split {<!--x-->{button ...}} MUST NOT reassemble into active Handlebars after DOMPurify.
            const splitHtml = renderNotificationMessage('{<!--x-->{button "pwn" html="<b class=pwn>X</b>"}}');
            const $split = $('<div>').html(splitHtml);
            expect($split.find('button').length).toBe(0);
            expect($split.find('b.pwn').length).toBe(0);

            // 5. Triple-brace {{{...}}} MUST NOT inject raw Handlebars expressions.
            const tripleHtml = renderNotificationMessage('{{{button "pwn" html="<b>X</b>"}}}');
            const $triple = $('<div>').html(tripleHtml);
            expect($triple.find('button').length).toBe(0);

            // 6. Benign notification placeholders & markdown continue working cleanly.
            const benignHtml = renderNotificationMessage('{user} updated {entityType} {entity} with **bold** and {{literal}}');
            const $benign = $('<div>').html(benignHtml);
            expect($benign.find('a[href="#User/view/u1"]').text()).toBe('Alice');
            expect($benign.find('a[href="#Account/view/a1"]').text()).toBe('Acme Corp');
            expect($benign.find('strong').text()).toBe('bold');
            expect($benign.text()).toContain('Alice updated account Acme Corp with bold and {{literal}}');

            done();
        });
    });

    it('view-helper escapes img helper, blocks CSS position bypasses, preserves mailto under linksInNewTab, and fixes button link href', done => {
        Espo.require(['view-helper', 'dompurify', 'handlebars'], (ViewHelper, DOMPurify, Handlebars) => {
            DOMPurify.removeAllHooks();
            const viewHelper = new ViewHelper();
            viewHelper.language = {
                translate: label => label,
                translatePath: path => path,
            };

            // (a) img Handlebars helper escapes attribute-breakout characters and handles null/undefined.
            const imgTemplate = Handlebars.compile('{{img src}}');
            const xssImgHtml = imgTemplate({src: 'x" onerror="window.__espoImgXss=1'});
            const $xssImg = $('<div>').html(xssImgHtml);
            expect($xssImg.find('img').length).toBe(1);
            expect($xssImg.find('img').attr('onerror')).toBeUndefined();
            expect($xssImg.find('img').attr('src')).toBe('img/x" onerror="window.__espoImgXss=1');

            const emptyImgHtml = imgTemplate({src: undefined});
            expect(emptyImgHtml).toBe('<img src="img/" alt="img">');

            const safeImgHtml = imgTemplate({src: 'logo.png'});
            expect(safeImgHtml).toBe('<img src="img/logo.png" alt="img">');

            // (b) DOMPurify uponSanitizeAttribute blocks UI-redressing CSS position bypasses while preserving benign CSS.
            const positionBypasses = [
                'position: fixed !important',
                'position: fixed!IMPORTANT',
                'position: fixed ! important',
                'position: /**/ fixed',
                'position: fixed !/**/important',
                '/* ; */ position: fixed',
                'position: ABSOLUTE !important',
                'position: sticky !important',
                'position: -webkit-sticky !important',
                'position: \\66 ixed',
                'position: f\\69 xed',
                'position: \\000066ixed',
                'p\\6f sition: fixed',
                'position: fixed !\\69 mportant',
                'position: var(--x, fixed)',
                '--p: absolute; position: var(--p)',
                'position: env(--x, fixed)',
            ];

            for (const css of positionBypasses) {
                const sanitized = DOMPurify.sanitize(`<div style="color: blue; ${css}; font-weight: bold">x</div>`).toString();
                const $el = $('<div>').html(sanitized).children().first();

                expect($el.get(0).style.position)
                    .withContext(`CSS position bypass must be stripped: ${css}`)
                    .toBe('');
                expect($el.attr('style') || '')
                    .withContext(`Raw style attr must not retain blocked position declaration: ${css}`)
                    .not.toMatch(/position|p\\6f/i);
                expect($el.get(0).style.color)
                    .withContext(`Safe color style must be preserved for: ${css}`)
                    .toBe('blue');
                expect($el.get(0).style.fontWeight)
                    .withContext(`Safe font-weight must be preserved for: ${css}`)
                    .toBe('bold');
            }

            // Benign position: relative and URL styles must remain intact.
            const benignSanitized = DOMPurify.sanitize(
                '<div style="position: relative !important; color: green; background-image: url(https://example.com/a.png)">ok</div>'
            ).toString();
            const $benignEl = $('<div>').html(benignSanitized).children().first();
            expect($benignEl.get(0).style.position).toBe('relative');
            expect($benignEl.get(0).style.color).toBe('green');
            expect($benignEl.attr('style')).toContain('https://example.com/a.png');

            // (c) transformMarkdownText converts mailto: links even when linksInNewTab is true, without adding target="_blank".
            const mdHtml = viewHelper.transformMarkdownText(
                '[Alice](mailto:alice@example.com) and [Bob](MAILTO:bob@example.com) and [Site](https://example.com)',
                {linksInNewTab: true}
            ).toString();
            const $md = $('<div>').html(mdHtml);
            const $anchors = $md.find('a');

            expect($anchors.length).toBe(3);

            expect($anchors.eq(0).attr('data-action')).toBe('mailTo');
            expect($anchors.eq(0).attr('data-email-address')).toBe('alice@example.com');
            expect($anchors.eq(0).attr('role')).toBe('button');
            expect($anchors.eq(0).attr('href')).toBeUndefined();
            expect($anchors.eq(0).attr('target')).toBeUndefined();

            expect($anchors.eq(1).attr('data-action')).toBe('mailTo');
            expect($anchors.eq(1).attr('data-email-address')).toBe('bob@example.com');
            expect($anchors.eq(1).attr('href')).toBeUndefined();
            expect($anchors.eq(1).attr('target')).toBeUndefined();

            expect($anchors.eq(2).attr('href')).toBe('https://example.com');
            expect($anchors.eq(2).attr('target')).toBe('_blank');
            expect($anchors.eq(2).attr('rel')).toBe('noopener noreferrer');

            // (d) button Handlebars helper sets href via .attr('href', link) without throwing TypeError.
            const linkBtnTemplate = Handlebars.compile("{{button 'create' label='Create' link=url style='primary'}}");
            let linkBtnHtml = '';

            expect(() => {
                linkBtnHtml = linkBtnTemplate({url: '#Account/create'});
            }).not.toThrow();

            const $linkBtn = $('<div>').html(linkBtnHtml).children().first();
            expect($linkBtn.prop('tagName')).toBe('A');
            expect($linkBtn.attr('href')).toBe('#Account/create');
            expect($linkBtn.attr('data-action')).toBe('create');
            expect($linkBtn.hasClass('btn-primary')).toBe(true);
            expect($linkBtn.text()).toBe('Create');

            // Quotes inside button link are safely encoded as attribute value (no attribute breakout).
            const quotedLinkHtml = linkBtnTemplate({url: '#Account/view/1" onclick="alert(1)'});
            const $quotedLink = $('<div>').html(quotedLinkHtml).children().first();
            expect($quotedLink.attr('onclick')).toBeUndefined();
            expect($quotedLink.attr('href')).toBe('#Account/view/1" onclick="alert(1)');

            // Non-link button continues rendering <button type="button">.
            const normalBtnHtml = Handlebars.compile("{{button 'save' label='Save'}}")({});
            const $normalBtn = $('<div>').html(normalBtnHtml).children().first();
            expect($normalBtn.prop('tagName')).toBe('BUTTON');
            expect($normalBtn.attr('type')).toBe('button');

            done();
        });
    });

    it('summernote-custom aceCodeview context.code() getter invokes codeview.purify before updating $editable and returning', done => {
        Espo.require(['helpers/misc/summernote-custom'], summernoteCustom => {
            const origSummernote = $.summernote;
            const origRequirePromise = Espo.loader.requirePromise;

            const cleanup = () => {
                $.summernote = origSummernote;
                Espo.loader.requirePromise = origRequirePromise;
            };

            const runCase = codeviewFilter => new Promise((resolve, reject) => {
                let buttonClick = null;
                let aceValue = '';

                const fakeAceEditor = {
                    setValue: val => { aceValue = val; },
                    getValue: () => aceValue,
                    setOptions: () => {},
                    setFontSize: () => {},
                    container: {style: {}},
                    renderer: {updateFontSize: () => {}},
                    getSession: () => ({
                        setUseWrapMode: () => {},
                        setUseWorker: () => {},
                    }),
                    setShowPrintMargin: () => {},
                    commands: {removeCommand: () => {}},
                    setHighlightActiveLine: () => {},
                    focus: () => {},
                    gotoLine: () => {},
                    on: () => {},
                    session: {setMode: () => {}},
                    destroy: () => {},
                };

                const fakeAce = {
                    edit: () => fakeAceEditor,
                    require: () => ({Mode: function () {}}),
                };

                Espo.loader.requirePromise = moduleName => {
                    if (moduleName === 'lib!ace') {
                        return Promise.resolve(fakeAce);
                    }

                    return Promise.resolve({});
                };

                $.summernote = {
                    options: {},
                    plugins: {},
                    ui: {
                        button: cfg => ({
                            render: () => {
                                buttonClick = cfg.click;
                                return $('<button>');
                            },
                        }),
                    },
                };

                summernoteCustom.init({
                    image: {image: 'Image'},
                    link: {link: 'Link'},
                    table: {table: 'Table'},
                });

                const $editor = $('<div>');
                const $codable = $('<textarea>');
                const $editable = $('<div><p>Initial</p></div>');
                $editor.append($codable, $editable);

                const purifyCalls = [];
                const context = {
                    options: {
                        espoView: {},
                        langInfo: {options: {codeview: 'Code'}},
                        codeviewFilter: codeviewFilter,
                    },
                    layoutInfo: {
                        editor: $editor,
                        editable: $editable,
                        codable: $codable,
                    },
                    memo: (name, fn) => {
                        if (name === 'button.aceCodeview') {
                            fn();
                        }
                    },
                    invoke: (cmd, arg) => {
                        if (cmd === 'codeview.purify') {
                            purifyCalls.push(arg);

                            if (codeviewFilter) {
                                return arg
                                    .replace(/<script[\s\S]*?<\/script>/gi, '')
                                    .replace(/<iframe\b[^>]*>[\s\S]*?<\/iframe>/gi, '');
                            }

                            return arg;
                        }
                    },
                    triggerEvent: () => {},
                };

                try {
                    $.summernote.plugins.aceCodeview(context);
                    expect(typeof buttonClick).toBe('function');

                    // Activate Ace codeview.
                    buttonClick();

                    setTimeout(() => {
                        try {
                            const dirtyHtml = '<p>Safe</p><script>window.__espoAceCodeviewXss = true;</script><iframe src="https://evil.example"></iframe>';
                            fakeAceEditor.setValue(dirtyHtml);

                            const result = context.code();

                            resolve({
                                result,
                                editableHtml: $editable.html(),
                                purifyCalls,
                                context,
                            });
                        } catch (err) {
                            reject(err);
                        }
                    }, 30);
                } catch (err) {
                    reject(err);
                }
            });

            window.__espoAceCodeviewXss = false;

            runCase(true)
                .then(resTrue => {
                    expect(resTrue.purifyCalls.length).toBe(1);
                    expect(resTrue.result).toBe('<p>Safe</p>');
                    expect(resTrue.editableHtml).toBe('<p>Safe</p>');
                    expect(resTrue.editableHtml).not.toContain('<script');
                    expect(resTrue.editableHtml).not.toContain('<iframe');

                    // Deactivate and confirm subsequent getter does not call purify again.
                    resTrue.context.destroyAceCodeview();
                    const callsAfterDeactivate = resTrue.purifyCalls.length;
                    expect(resTrue.context.code()).toBe('<p>Safe</p>');
                    expect(resTrue.purifyCalls.length).toBe(callsAfterDeactivate);

                    return runCase(false);
                })
                .then(resFalse => {
                    // When codeviewFilter is false, codeview.purify is still invoked consistently with deactivate() and returns value unmodified.
                    expect(resFalse.purifyCalls.length).toBe(1);
                    expect(resFalse.result).toContain('<iframe');
                    resFalse.context.destroyAceCodeview();

                    expect(window.__espoAceCodeviewXss).toBe(false);
                    delete window.__espoAceCodeviewXss;
                    cleanup();
                    done();
                })
                .catch(err => {
                    delete window.__espoAceCodeviewXss;
                    cleanup();
                    fail(err);
                    done();
                });
        });
    });
});
