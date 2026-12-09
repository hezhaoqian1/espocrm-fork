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

describe('stream and notification views undefined text handling', () => {
    let textSpy;

    const createModel = (attrs) => ({
        id: attrs.id || 'rec1',
        attributes: attrs,
        get(key) {
            return this.attributes[key];
        },
        has(key) {
            return Object.prototype.hasOwnProperty.call(this.attributes, key) &&
                this.attributes[key] !== undefined;
        },
    });

    const hydrateView = (ViewClass, attrs, options = {}) => {
        const view = Object.create(ViewClass.prototype);

        view.options = options;
        view.model = createModel(attrs);
        view.messageData = {};
        view.isThis = false;
        view.isUserStream = true;
        view.getUser = () => ({id: 'currentUser', isAdmin: () => false});

        const avatarSpy = jasmine.createSpy('getAvatarHtml').and.callFake(
            (id) => `<img src="?entryPoint=avatar&id=${id}">`
        );
        view._avatarSpy = avatarSpy;
        view.getHelper = () => ({
            getAvatarHtml: avatarSpy,
            getAppParam: () => 'system',
            transformMarkdownText: (s) => s,
            escapeString: (s) => s,
        });
        view.getMetadata = () => ({get: () => null});
        // Match real Language.translate behavior: returns key verbatim (including null/undefined).
        view.getLanguage = () => ({
            translate: (s) => s,
            translateOption: (v) => v,
        });
        view.getPreferences = () => ({get: () => 'en_US'});
        view.getConfig = () => ({get: () => 'en_US'});
        view.translate = (s) => s;
        view.isToUpperCaseStringItems = () => false;
        view.createField = () => {};
        view._createdViews = [];
        view.createView = (name, viewName, opts) => {
            view._createdViews.push({name, viewName, options: opts});
        };
        view.assignView = () => {};
        view.addActionHandler = () => {};
        view.listenTo = () => {};
        view.listenToOnce = () => {};
        view.wait = () => {};
        view.createMessage = () => {};
        view.getFieldManager = () => ({
            getViewName: () => 'views/fields/base',
            getEntityTypeFieldAttributeList: () => ['name'],
        });
        view.getModelFactory = () => ({
            create: () => Promise.resolve({
                entityType: 'Account',
                set: () => {},
                getFieldType: () => 'varchar',
                getFieldParam: () => null,
                clone: () => ({set: () => {}}),
            }),
        });

        return view;
    };

    const expectNoUndefinedTextCalls = () => {
        const badCalls = textSpy.calls.all().filter(
            call => call.args.length > 0 && call.args[0] === undefined
        );

        expect(badCalls.length).toBe(0);
    };

    const expectCleanAnchor = ($el, expectedText = '') => {
        const el = $el instanceof jQuery ? $el.get(0) : $el;
        expect(el).toBeTruthy();
        expect(el.textContent).toBe(expectedText);

        const href = el.getAttribute('href') || '';
        expect(href).not.toContain('undefined');
        expect(href).not.toContain('null');

        const dataId = el.getAttribute('data-id');
        if (dataId !== null) {
            expect(dataId).not.toBe('undefined');
            expect(dataId).not.toBe('null');
        }

        const dataScope = el.getAttribute('data-scope');
        if (dataScope !== null) {
            expect(dataScope).not.toBe('undefined');
            expect(dataScope).not.toBe('null');
        }
    };

    beforeEach(() => {
        textSpy = spyOn($.fn, 'text').and.callThrough();
    });

    it('notification/items/base normalizes unset messageTemplate and guards undefined dataset in getIconHtml', done => {
        Espo.require(['views/notification/items/base', 'views/stream/message'], (BaseNotifView, MessageStreamView) => {
            const baseNotif = hydrateView(BaseNotifView, {});
            baseNotif.createMessage = BaseNotifView.prototype.createMessage;
            baseNotif.messageData = {entity: 'Case 1'};

            expect(() => baseNotif.createMessage()).not.toThrow();
            expect(baseNotif.messageTemplate).toBe('');
            expect(baseNotif._createdViews.length).toBe(1);
            expect(baseNotif._createdViews[0].options.messageTemplate).toBe('');

            const msgStream = Object.create(MessageStreamView.prototype);
            msgStream.options = {
                messageTemplate: baseNotif._createdViews[0].options.messageTemplate,
                messageData: {entity: $('<a>').text('Case 1')},
            };
            expect(() => msgStream.setup()).not.toThrow();
            expect(msgStream.templateContent).toBe('');

            // Test getIconHtml with undefined id and entityType
            baseNotif.getMetadata = () => ({
                get: (path) => path.endsWith('.iconClass') ? 'fas fa-briefcase' : null,
            });
            const iconHtml = baseNotif.getIconHtml(undefined, undefined);
            expect(iconHtml).not.toContain('data-id="undefined"');
            expect(iconHtml).not.toContain('data-scope="undefined"');
            done();
        });
    });

    it('all notification item views handle empty data cleanly with real translateEntityType', done => {
        Espo.require([
            'views/notification/items/assign',
            'views/notification/items/email-received',
            'views/notification/items/entity-removed',
            'views/notification/items/message',
            'views/notification/items/email-inbox',
            'crm:views/notification/items/event-attendee',
        ], (AssignView, EmailRecView, RemovedView, MsgView, EmailInboxView, EventAttendeeView) => {
            // Note: hydrateView does NOT override translateEntityType, so real BaseNotificationItemView.translateEntityType runs!
            const assignView = hydrateView(AssignView, {data: {}});
            assignView.setup();
            expectCleanAnchor(assignView.messageData['user'], '');
            expect(assignView.messageData['user'].attr('data-id')).toBeUndefined();

            const emailRecView = hydrateView(EmailRecView, {
                data: {personEntityId: 'c1'},
            });
            emailRecView.setup();
            expectCleanAnchor(emailRecView.messageData['from'], '');
            expect(emailRecView.messageData['from'].attr('data-scope')).toBeUndefined();

            const removedView = hydrateView(RemovedView, {data: {}});
            removedView.setup();
            expectCleanAnchor(removedView.messageData['user'], '');
            expectCleanAnchor(removedView.messageData['entity'], '');
            expect(removedView.messageData['entity'].attr('data-id')).toBeUndefined();
            expect(removedView.messageData['entity'].attr('data-scope')).toBeUndefined();

            const msgView = hydrateView(MsgView, {data: {}});
            msgView.setup();
            expectCleanAnchor(msgView.messageData['user'], '');
            expectCleanAnchor(msgView.messageData['entity'], '');

            const inboxView = hydrateView(EmailInboxView, {data: {}});
            inboxView.setup();
            expectCleanAnchor(inboxView.messageData['entity'], '');
            expect(inboxView.messageData['entity'].getAttribute('data-id')).toBeNull();
            expectCleanAnchor(inboxView.messageData['user'], '');
            expect(inboxView.messageData['user'].getAttribute('data-id')).toBeNull();

            const attendeeView = hydrateView(EventAttendeeView, {data: {}});
            attendeeView.setup();
            expectCleanAnchor(attendeeView.messageData['entity'], '');
            expectCleanAnchor(attendeeView.messageData['user'], '');

            expectNoUndefinedTextCalls();
            done();
        });
    });
});
