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

describe('email helper, phone/checklist/color/stream fields, and modal UX/security hardening', () => {
    const createStubModel = attrs => ({
        attributes: {...attrs},
        id: attrs.id || 'rec-1',
        entityType: attrs.entityType || 'Email',
        get(key) {
            return this.attributes[key];
        },
        set(key, val) {
            this.attributes[key] = val;
        },
        getFieldParam() {
            return null;
        },
    });

    it('EmailHelper escapes HTML in forward/reply headers, handles null subject and existing Fwd:/Fw:, preserves quoted name, and includes model fromName', done => {
        Espo.require(['email-helper'], EmailHelper => {
            const helper = Object.create(EmailHelper.prototype);
            helper.erasedPlaceholder = 'ERASED:';
            helper.language = {
                translate(label) {
                    return label;
                },
            };
            helper.dateTime = {
                toDisplay: v => v,
                getReadableShortDateTimeFormat: () => 'MMM D',
                toMoment: () => ({
                    format: () => 'Jan 1',
                    year: () => 2026,
                }),
                getNowMoment: () => ({
                    year: () => 2026,
                }),
            };

            // 1. Null subject must not throw TypeError; existing Fwd:/Fw: must not duplicate prefix.
            const nullSubjectModel = createStubModel({
                isHtml: true,
                name: null,
                body: null,
            });
            const nullForward = helper.getForwardAttributes(nullSubjectModel);
            expect(nullForward.name).toBe('Fwd: ');
            expect(nullForward.body).not.toContain('null');

            const alreadyFwdModel = createStubModel({
                isHtml: false,
                name: 'Fwd: Quarterly Report',
                body: 'Hello',
            });
            expect(helper.getForwardAttributes(alreadyFwdModel).name).toBe('Fwd: Quarterly Report');

            const alreadyFwModel = createStubModel({
                isHtml: false,
                name: 'fw: Contract',
                body: 'Hello',
            });
            expect(helper.getForwardAttributes(alreadyFwModel).name).toBe('fw: Contract');

            // 2. HTML forward MUST escape sender/recipient names, addresses, and subject.
            const xssForwardModel = createStubModel({
                isHtml: true,
                name: '<img src=x onerror=alert(1)> Subject',
                from: 'sender"<b>@example.com',
                to: 'rcpt<script>@example.com',
                nameHash: {
                    'sender"<b>@example.com': 'Alice <svg onload=alert(2)>',
                    'rcpt<script>@example.com': 'Bob <img src=y onerror=alert(3)>',
                },
                dateSent: '2026-01-01 10:00:00',
                body: '<p>Safe body</p>',
            });
            const fwdAttrs = helper.getForwardAttributes(xssForwardModel);
            expect(fwdAttrs.body).not.toContain('<img src=x');
            expect(fwdAttrs.body).not.toContain('<svg onload=');
            expect(fwdAttrs.body).not.toContain('<img src=y');
            expect(fwdAttrs.body).not.toContain('<script>');
            expect(fwdAttrs.body).toContain('&lt;img src&#x3D;x onerror&#x3D;alert(1)&gt; Subject');
            expect(fwdAttrs.body).toContain('Alice &lt;svg onload&#x3D;alert(2)&gt;');
            expect(fwdAttrs.body).toContain('Bob &lt;img src&#x3D;y onerror&#x3D;alert(3)&gt;');

            // 3. parseNameFromStringAddress must strip outer quotes without chopping last char.
            expect(helper.parseNameFromStringAddress('"John Doe" <john@example.com>')).toBe('John Doe');
            expect(helper.parseNameFromStringAddress('"" <empty@example.com>')).toBe('');
            expect(helper.parseNameFromStringAddress('" <single@example.com>')).toBe('"');

            // 4. addReplyBodyAttributes must include model.get('fromName') when populated AND HTML-escape it.
            const replyModel = createStubModel({
                isHtml: true,
                from: 'alice@example.com',
                fromName: 'Alice <img src=x onerror=alert(4)>',
                dateSent: '2026-01-01 10:00:00',
                body: '<p>Original</p>',
            });
            const replyAttrs = {};
            helper.addReplyBodyAttributes(replyModel, replyAttrs);
            expect(replyAttrs.body).toContain('Jan 1, Alice &lt;img src&#x3D;x onerror&#x3D;alert(4)&gt;:');
            expect(replyAttrs.body).not.toContain('<img src=x');

            // 5. Plain-text forward & reply must NOT HTML-escape characters (& / < / >).
            const plainModel = createStubModel({
                isHtml: false,
                name: 'A & B <Report>',
                from: 'alice@example.com',
                fromName: 'Alice & Co',
                nameHash: {'alice@example.com': 'Alice & Co'},
                dateSent: '2026-01-01 10:00:00',
                body: 'Line 1',
            });
            const plainFwd = helper.getForwardAttributes(plainModel);
            expect(plainFwd.body).toContain('from: Alice & Co <alice@example.com>');
            expect(plainFwd.body).toContain('subject: A & B <Report>');
            expect(plainFwd.body).not.toContain('&amp;');

            const plainReply = {};
            helper.addReplyBodyAttributes(plainModel, plainReply);
            expect(plainReply.body).toContain('Jan 1, Alice & Co:');
            expect(plainReply.body).not.toContain('&amp;');

            done();
        });
    });

    it('PhoneFieldView.itemValidate validates item.phoneNumber instead of undefined item.number', done => {
        Espo.require(['views/fields/phone'], PhoneFieldView => {
            const view = Object.create(PhoneFieldView.prototype);
            view.name = 'phoneNumber';
            view.dataFieldName = 'phoneNumberData';
            view.useInternational = false;
            view.validationRegExp = /^[0-9A-Za-z_@:#\+\(\)\-\. ]+$/;
            view.translate = key => key;
            view.getLabelText = () => 'Phone';

            const validationMessages = [];
            view.showValidationMessage = (msg, selector) => {
                validationMessages.push({msg, selector});
            };

            // Invalid characters in phoneNumber MUST fail validation.
            const invalid = view.itemValidate({phoneNumber: '123<script>!', type: 'Mobile'}, 0);
            expect(invalid).toBe(true);
            expect(validationMessages.length).toBe(1);
            expect(validationMessages[0].msg).toBe('fieldPhoneInvalidCharacters');

            // Valid phoneNumber MUST pass validation.
            validationMessages.length = 0;
            const valid = view.itemValidate({phoneNumber: '+1 (555) 123-4567', type: 'Mobile'}, 0);
            expect(valid).toBe(false);
            expect(validationMessages.length).toBe(0);

            done();
        });
    });

    it('ChecklistFieldView.fetch and ArrayFieldAddModalView.processQuickSearch escape option quotes/backslashes in selectors', done => {
        Espo.require(['views/fields/checklist', 'views/modals/array-field-add'], (ChecklistFieldView, ArrayFieldAddModalView) => {
            // 1. ChecklistFieldView.fetch()
            const opt1 = '12" Pipe\\Elbow';
            const opt2 = 'Normal';

            const checklist = Object.create(ChecklistFieldView.prototype);
            checklist.name = 'items';
            checklist.isInversed = false;
            checklist.params = {options: [opt1, opt2]};

            const $container = $('<div>');
            const input1 = document.createElement('input');
            input1.type = 'checkbox';
            input1.setAttribute('data-name', opt1);
            input1.checked = true;
            const input2 = document.createElement('input');
            input2.type = 'checkbox';
            input2.setAttribute('data-name', opt2);
            input2.checked = false;
            $container.append(input1, input2);
            checklist.$el = $container;

            const fetched = checklist.fetch();
            expect(fetched.items).toEqual([opt1]);

            // 2. ArrayFieldAddModalView.processQuickSearch()
            const modal = Object.create(ArrayFieldAddModalView.prototype);
            modal.optionList = [opt1, opt2];
            modal.translations = {[opt1]: opt1, [opt2]: opt2};

            const $modalEl = $('<div><div class="no-data hidden"></div><ul></ul></div>');
            const li1 = document.createElement('li');
            li1.className = 'list-group-item';
            li1.setAttribute('data-name', opt1);
            const li2 = document.createElement('li');
            li2.className = 'list-group-item';
            li2.setAttribute('data-name', opt2);
            $modalEl.find('ul').append(li1, li2);
            modal.$el = $modalEl;
            modal.$noData = $modalEl.find('.no-data');

            expect(() => modal.processQuickSearch('12"')).not.toThrow();
            expect($(li1).hasClass('hidden')).toBe(false);
            expect($(li2).hasClass('hidden')).toBe(true);

            done();
        });
    });

    it('StreamPostFieldView handles regex metacharacters in mention handles and $& in display names without crashing or expanding', done => {
        Espo.require(['views/stream/fields/post', 'views/fields/text'], (StreamPostFieldView, TextFieldView) => {
            const view = Object.create(StreamPostFieldView.prototype);
            const origGetValue = TextFieldView.prototype.getValueForDisplay;

            view.model = createStubModel({
                post: 'Ping @alice+qa(1) and @bob.dev',
                data: {
                    mentions: {
                        '@alice+qa(1)': {id: 'u-1', name: 'Alice $& Ops'},
                        '@bob.dev': {id: 'u-2', name: 'Bob Dev'},
                    },
                },
            });
            view.name = 'post';
            view.getUser = () => ({id: 'u-1'});
            view.getHelper = () => ({
                transformMarkdownText(md) {
                    const html = md.replace(/\[([^\]]+)\]\(([^)]+)\)/g, '<a href="$2">$1</a>');
                    return {toString: () => html};
                },
                getAvatarHtml: () => '<img class="avatar-link" src="avatar.png">',
            });

            // Stub super.getValueForDisplay via model attribute read path
            view.getValueForDisplay = () => view.model.get('post');
            expect(typeof origGetValue).toBe('function');

            // Call prototype method directly so super.getValueForDisplay resolves on TextFieldView
            // Provide params/options expected by TextFieldView.getValueForDisplay
            view.params = {};
            view.options = {};
            delete view.getValueForDisplay;

            const html = view.getTransformedValue();
            expect(html).toContain('Alice $&amp; Ops');
            expect(html).not.toContain('@alice+qa(1)');
            expect(html).toContain('Bob Dev');
            expect(html).toContain('href="#User/view/u-1"');
            expect(html).toContain('href="#User/view/u-2"');

            done();
        });
    });

    it('ViewMapModalView uses single # in href, ComposeEmailModalView removes after:save listener on cancel, and ColorFieldView keeps active in class', done => {
        Espo.require([
            'views/modals/view-map',
            'views/modals/compose-email',
            'views/fields/color',
        ], (ViewMapModalView, ComposeEmailModalView, ColorFieldView) => {
            // 1. ViewMapModalView single '#' href
            const mapModal = Object.create(ViewMapModalView.prototype);
            mapModal.options = {field: 'billingAddress'};
            mapModal.model = createStubModel({id: 'acc-1', entityType: 'Account'});
            mapModal.translate = () => 'Billing Address';
            mapModal.getFieldManager = () => ({getViewName: () => 'views/fields/map'});
            mapModal.createView = () => {};

            mapModal.setup();
            expect(mapModal.headerElement.getAttribute('href')).toBe('#AddressMap/view/Account/acc-1/billingAddress');

            // 2. ComposeEmailModalView.actionSaveDraft unbinds after:save on cancel:save
            const composeModal = Object.create(ComposeEmailModalView.prototype);
            const handlers = {};
            const editView = {
                model: createStubModel({id: 'email-1'}),
                once(ev, fn) {
                    handlers[ev] = handlers[ev] || [];
                    handlers[ev].push(fn);
                },
                off(ev, fn) {
                    handlers[ev] = (handlers[ev] || []).filter(h => h !== fn);
                },
                trigger(ev) {
                    const list = (handlers[ev] || []).slice();
                    handlers[ev] = [];
                    list.forEach(fn => fn());
                },
                saveDraft() {
                    return Promise.resolve();
                },
            };
            composeModal.getRecordView = () => editView;
            composeModal.disableButton = () => {};
            composeModal.enableButton = () => {};
            composeModal.translate = s => s;
            composeModal.$el = $('<div><button data-name="cancel"></button></div>');

            let afterSaveCount = 0;
            composeModal.trigger = ev => {
                if (ev === 'after:save') {
                    afterSaveCount++;
                }
            };

            const origSuccess = Espo.Ui.success;
            Espo.Ui.success = () => {};
            try {
                composeModal.actionSaveDraft();
                editView.trigger('cancel:save');
                editView.trigger('after:save');
                expect(afterSaveCount).toBe(0);
            } finally {
                Espo.Ui.success = origSuccess;
            }

            // 3. ColorFieldView editTemplateContent places active in class, not data-action
            const colorView = new ColorFieldView({
                model: createStubModel({color: 0}),
                name: 'color',
                mode: 'edit',
                helper: {themeManager: {getParam: () => ['#ff0000']}},
            });
            const tpl = colorView.editTemplateContent;
            expect(tpl).not.toContain('data-action="selectColor{{#if');
            expect(tpl).toContain('class="dropdown-item{{#if selected}} active{{/if}}"');
            expect(tpl).toContain('class="dropdown-item{{#if isNull}} active{{/if}}"');
            expect(tpl).toContain('data-action="selectColor"');

            done();
        });
    });

    it('CampaignUnsubscribeView and LoginAsModal encode path and query parameters with encodeURIComponent', done => {
        Espo.require([
            'crm:views/campaign/unsubscribe',
            'views/user/modals/login-as',
        ], (CampaignUnsubscribeView, LoginAsModalView) => {
            // 1. CampaignUnsubscribeView
            const unsub = Object.create(CampaignUnsubscribeView.prototype);
            const registeredActions = {};
            unsub.options = {
                actionData: {
                    emailAddress: 'alice+tag#1@example.com',
                    hash: 'h/a?s=h',
                    isSubscribed: true,
                },
            };
            unsub.addActionHandler = (name, fn) => {
                registeredActions[name] = fn;
            };
            unsub.reRender = () => Promise.resolve();
            unsub.translate = s => s;

            let postedUrl = null;
            const origPost = Espo.Ajax.postRequest;
            const origNotifyWait = Espo.Ui.notifyWait;
            const origSuccess = Espo.Ui.success;
            const origNotify = Espo.Ui.notify;
            Espo.Ajax.postRequest = url => {
                postedUrl = url;
                return Promise.resolve();
            };
            Espo.Ui.notifyWait = () => {};
            Espo.Ui.success = () => {};
            Espo.Ui.notify = () => {};

            try {
                unsub.setup();
                registeredActions.unsubscribe();
                expect(postedUrl).toBe(
                    'Campaign/unsubscribe/' +
                    encodeURIComponent('alice+tag#1@example.com') + '/' +
                    encodeURIComponent('h/a?s=h')
                );
            } finally {
                Espo.Ajax.postRequest = origPost;
                Espo.Ui.notifyWait = origNotifyWait;
                Espo.Ui.success = origSuccess;
                Espo.Ui.notify = origNotify;
            }

            // 2. LoginAsModalView
            const loginAs = Object.create(LoginAsModalView.prototype);
            loginAs.model = createStubModel({name: 'Target User'});
            loginAs.options = {
                anotherUser: 'alice+ops&x=1',
                username: 'admin#1',
            };
            loginAs.translate = s => s;
            loginAs.setup();

            expect(loginAs.url).toBe(
                '?entryPoint=loginAs&anotherUser=' +
                encodeURIComponent('alice+ops&x=1') +
                '&username=' +
                encodeURIComponent('admin#1')
            );

            done();
        });
    });
});
