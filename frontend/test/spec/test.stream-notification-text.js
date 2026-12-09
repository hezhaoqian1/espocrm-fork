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
            getEntityTypeFieldAttributeList: (et, field) => [field || 'name'],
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

    it('stream/notes/email-received handles empty data, missing names/ids, and valid data cleanly', done => {
        Espo.require(['views/stream/notes/email-received'], ViewClass => {
            const emptyView = hydrateView(ViewClass, {
                parentType: 'Case',
                parentId: 'c1',
                data: {
                    personEntityId: 'p1',
                },
            });
            emptyView.setup();

            expectNoUndefinedTextCalls();
            expectCleanAnchor(emptyView.messageData['email'], '');
            expect(emptyView.messageData['email'].attr('data-id')).toBeUndefined();
            expectCleanAnchor(emptyView.messageData['from'], '');
            expect(emptyView.messageData['from'].attr('data-scope')).toBeUndefined();

            // Positive case
            const validView = hydrateView(ViewClass, {
                parentType: 'Case',
                parentId: 'c1',
                data: {
                    emailId: 'e1',
                    emailName: 'Hello Subject',
                    personEntityType: 'Contact',
                    personEntityId: 'p1',
                    personEntityName: 'Jane Doe',
                },
            });
            validView.setup();
            expectCleanAnchor(validView.messageData['email'], 'Hello Subject');
            expect(validView.messageData['email'].attr('href')).toBe('#Email/view/e1');
            expectCleanAnchor(validView.messageData['from'], 'Jane Doe');
            expect(validView.messageData['from'].attr('href')).toBe('#Contact/view/p1');
            done();
        });
    });

    it('stream/notes/email-sent handles empty data and valid person data cleanly', done => {
        Espo.require(['views/stream/notes/email-sent'], ViewClass => {
            const emptyView = hydrateView(ViewClass, {
                parentType: 'Case',
                parentId: 'c1',
                data: {},
            });
            emptyView.setup();

            expectNoUndefinedTextCalls();
            expectCleanAnchor(emptyView.messageData['by'], '');
            expect(emptyView.messageData['by'].attr('data-scope')).toBeUndefined();
            expect(emptyView.messageData['by'].attr('data-id')).toBeUndefined();

            const validView = hydrateView(ViewClass, {
                parentType: 'Case',
                parentId: 'c1',
                data: {
                    emailId: 'e2',
                    emailName: 'Sent Subject',
                    personEntityType: 'User',
                    personEntityId: 'u1',
                    personEntityName: 'Alice',
                },
            });
            validView.setup();
            expectCleanAnchor(validView.messageData['by'], 'Alice');
            expect(validView.messageData['by'].attr('href')).toBe('#User/view/u1');
            done();
        });
    });

    it('stream/notes/create handles missing names/ids, null array entries, and avoids getAvatarHtml(null/undefined)', done => {
        Espo.require(['views/stream/notes/create'], ViewClass => {
            const view = hydrateView(ViewClass, {
                parentType: 'Case',
                parentId: 'c1',
                data: {
                    assignedUsers: [{id: 'u1'}],
                },
            });
            view.setup();

            expectNoUndefinedTextCalls();
            expect(view.assignedUserName).toBe('u1');
            expectCleanAnchor(view.messageData['assignee'].find('a'), 'u1');
            expect(view._avatarSpy).toHaveBeenCalledWith('u1', 'small', 16, 'avatar-link');

            // Single null entry in assignedUsers must not throw or call getAvatarHtml(null)
            const nullEntryView = hydrateView(ViewClass, {
                parentType: 'Case',
                parentId: 'c1',
                data: {
                    assignedUsers: [null],
                },
            });
            expect(() => nullEntryView.setup()).not.toThrow();
            expect(nullEntryView._avatarSpy).not.toHaveBeenCalled();
            expectCleanAnchor(nullEntryView.messageData['assignee'].find('a'), '');
            expect(nullEntryView.messageData['assignee'].find('a').attr('data-id')).toBeUndefined();

            // Multi-user element with empty object and null entry
            const multiView = hydrateView(ViewClass, {parentType: 'Case', parentId: 'c1', data: {}});
            const wrapper = multiView.createUsersElement([null, {}, {id: 'u2', name: 'Bob'}]);
            const anchors = wrapper.querySelectorAll('a');
            expect(anchors.length).toBe(2);
            expectCleanAnchor(anchors[0], '');
            expect(anchors[0].getAttribute('data-id')).toBeNull();
            expectCleanAnchor(anchors[1], 'Bob');
            expect(anchors[1].getAttribute('href')).toBe('#User/view/u2');
            expect(multiView._avatarSpy.calls.count()).toBe(1);
            expect(multiView._avatarSpy).toHaveBeenCalledWith('u2', 'small', 16, 'avatar-link');
            done();
        });
    });

    it('stream/notes/assign handles empty data, null entries, and avoids getAvatarHtml(null/undefined)', done => {
        Espo.require(['views/stream/notes/assign'], ViewClass => {
            const view = hydrateView(ViewClass, {
                parentType: 'Case',
                parentId: 'c1',
                data: {},
            });
            view.setup();

            expectNoUndefinedTextCalls();
            expect(view._avatarSpy).not.toHaveBeenCalled();
            const $link = view.messageData['assignee'].find('a');
            expectCleanAnchor($link, '');
            expect($link.attr('data-id')).toBeUndefined();

            const wrapper = view.createUsersElement([null, {}, {id: 'u9', name: 'Carol'}]);
            const anchors = wrapper.querySelectorAll('a');
            expect(anchors.length).toBe(2);
            expectCleanAnchor(anchors[0], '');
            expect(anchors[0].getAttribute('data-id')).toBeNull();
            expectCleanAnchor(anchors[1], 'Carol');
            expect(view._avatarSpy.calls.count()).toBe(1);
            expect(view._avatarSpy).toHaveBeenCalledWith('u9', 'small', 16, 'avatar-link');
            done();
        });
    });

    it('stream/notes/create-related and relate handle empty data without null/undefined href or text', done => {
        Espo.require(['views/stream/notes/create-related', 'views/stream/notes/relate'], (CreateRel, Rel) => {
            for (const ViewClass of [CreateRel, Rel]) {
                const emptyView = hydrateView(ViewClass, {
                    parentType: 'Account',
                    parentId: 'a1',
                    data: {},
                });
                emptyView.setup();
                expectCleanAnchor(emptyView.messageData['relatedEntity'], '');
                expect(emptyView.messageData['relatedEntity'].attr('data-id')).toBeUndefined();
                expect(emptyView.messageData['relatedEntity'].attr('data-scope')).toBeUndefined();

                const validView = hydrateView(ViewClass, {
                    parentType: 'Account',
                    parentId: 'a1',
                    data: {entityType: 'Task', entityId: 't1', entityName: 'Follow up'},
                });
                validView.setup();
                expectCleanAnchor(validView.messageData['relatedEntity'], 'Follow up');
                expect(validView.messageData['relatedEntity'].attr('href')).toBe('#Task/view/t1');
            }

            expectNoUndefinedTextCalls();
            done();
        });
    });

    it('crm stream/notes/event-confirmation handles empty related fields and valid invitee cleanly', done => {
        Espo.require(['crm:views/stream/notes/event-confirmation'], ViewClass => {
            const emptyView = hydrateView(ViewClass, {
                data: {status: 'Accepted'},
            });
            emptyView.setup();

            expectNoUndefinedTextCalls();
            expectCleanAnchor(emptyView.messageData['invitee'], '');
            expect(emptyView.messageData['invitee'].attr('data-id')).toBeUndefined();
            expect(emptyView.messageData['invitee'].attr('data-scope')).toBeUndefined();

            const validView = hydrateView(ViewClass, {
                relatedType: 'Contact',
                relatedId: 'c1',
                relatedName: 'John Smith',
                data: {status: 'Accepted'},
            });
            validView.setup();
            expectCleanAnchor(validView.messageData['invitee'], 'John Smith');
            expect(validView.messageData['invitee'].attr('href')).toBe('#Contact/view/c1');
            done();
        });
    });

    it('stream/notes/update handles null data, missing/primitive attributes.was, and non-array fields without mutating model data', done => {
        Espo.require(['views/stream/notes/update'], UpdateView => {
            const runSetup = (attrs) => new Promise((resolve, reject) => {
                const view = hydrateView(UpdateView, attrs);
                let innerPromise = null;
                const setSpy = jasmine.createSpy('modelWas.set');
                const cloneSetSpy = jasmine.createSpy('modelBecame.set');
                view._setSpy = setSpy;
                view._cloneSetSpy = cloneSetSpy;

                view.getModelFactory = () => ({
                    create: () => {
                        innerPromise = Promise.resolve({
                            entityType: 'Account',
                            set: setSpy,
                            getFieldType: () => 'varchar',
                            getFieldParam: () => null,
                            clone: () => ({set: cloneSetSpy}),
                        });

                        return innerPromise;
                    },
                });

                view.wait = (flag) => {
                    if (!flag) {
                        resolve(view);
                    }
                };

                try {
                    view.setup();
                    if (innerPromise) {
                        innerPromise.catch(reject);
                    }
                } catch (err) {
                    reject(err);
                }
            });

            const origData = {fields: ['name']};

            Promise.all([
                runSetup({parentType: 'Account', data: null}),
                runSetup({parentType: 'Account', data: origData}),
                runSetup({parentType: 'Account', data: {fields: ['name'], attributes: {was: 'primitive', became: 123}}}),
                runSetup({parentType: 'Account', data: {fields: ['length'], attributes: {was: [], became: []}}}),
                runSetup({parentType: 'Account', data: {fields: ['toString'], attributes: {was: {}, became: {}}}}),
                runSetup({parentType: 'Account', data: {fields: 'not-an-array'}}),
            ]).then(([nullView, noWasView, primitiveWasView, arrayWasView, protoWasView, badFieldsView]) => {
                expect(nullView.fieldDataList).toEqual([]);
                expect(noWasView.fieldDataList).toEqual([
                    {field: 'name', noValues: true, label: 'name'},
                ]);
                // Must NOT mutate model.attributes.data in place
                expect(Object.prototype.hasOwnProperty.call(origData, 'attributes')).toBe(false);

                expect(primitiveWasView.fieldDataList).toEqual([
                    {field: 'name', noValues: true, label: 'name'},
                ]);
                expect(primitiveWasView._setSpy).not.toHaveBeenCalled();
                expect(primitiveWasView._cloneSetSpy).not.toHaveBeenCalled();

                // Array was/became must not match 'length' in [] or call model.set([])
                expect(arrayWasView.fieldDataList).toEqual([
                    {field: 'length', noValues: true, label: 'length'},
                ]);
                expect(arrayWasView._setSpy).not.toHaveBeenCalled();
                expect(arrayWasView._cloneSetSpy).not.toHaveBeenCalled();

                // Plain object was must not match Object.prototype keys like 'toString'
                expect(protoWasView.fieldDataList).toEqual([
                    {field: 'toString', noValues: true, label: 'toString'},
                ]);

                expect(badFieldsView.fieldDataList).toEqual([]);
                done();
            }).catch(err => {
                fail(err);
                done();
            });
        });
    });

    it('stream/notes/status handles null data, missing value, and non-string translation safely', done => {
        Espo.require(['views/stream/notes/status'], StatusView => {
            const statusView = hydrateView(StatusView, {
                parentType: 'Case',
                data: null,
            });
            const translateOptionSpy = jasmine.createSpy('translateOption');
            statusView.getLanguage = () => ({translateOption: translateOptionSpy});
            statusView.translate = () => null;

            expect(() => statusView.setup()).not.toThrow();
            expect(translateOptionSpy).not.toHaveBeenCalled();
            expect(statusView.statusText).toBe('');
            expect(statusView.statusStyle).toBe('default');
            expect(statusView.messageData['field']).toBe('');

            // Non-string truthy translation value
            const weirdLabelView = hydrateView(StatusView, {
                parentType: 'Case',
                data: {value: 'Closed'},
            });
            weirdLabelView.translate = () => ({unexpected: true});
            expect(() => weirdLabelView.setup()).not.toThrow();
            expect(weirdLabelView.messageData['field']).toBe('');
            done();
        });
    });

    it('notification/items/base + stream/message do not crash when messageTemplate & messageName are unset, and getIconHtml guards undefined dataset', done => {
        Espo.require(['views/notification/items/base', 'views/stream/message'], (BaseNotifView, MessageStreamView) => {
            const baseNotif = hydrateView(BaseNotifView, {});
            baseNotif.createMessage = BaseNotifView.prototype.createMessage;
            baseNotif.messageData = {entity: 'Case 1'};

            expect(() => baseNotif.createMessage()).not.toThrow();
            expect(baseNotif.messageTemplate).toBe('');
            expect(baseNotif._createdViews.length).toBe(1);
            expect(baseNotif._createdViews[0].options.messageTemplate).toBe('');

            // Execute real MessageStreamView.setup() with both empty and undefined messageTemplate
            for (const tpl of [baseNotif._createdViews[0].options.messageTemplate, undefined]) {
                const msgStream = Object.create(MessageStreamView.prototype);
                msgStream.options = {
                    messageTemplate: tpl,
                    messageData: {entity: $('<a>').text('Case 1')},
                };
                expect(() => msgStream.setup()).not.toThrow();
                expect(msgStream.templateContent).toBe('');
            }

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
