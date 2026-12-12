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

describe('admin layout, field, import, and utility views undefined text handling', () => {
    let textSpy;
    let attrSpy;

    const createModel = (attrs) => ({
        id: attrs.id || 'rec1',
        entityType: attrs.entityType || 'Account',
        attributes: attrs,
        get(key) {
            return this.attributes[key];
        },
    });

    const expectNoUndefinedTextCalls = () => {
        const badCalls = textSpy.calls.all().filter(
            call => call.args.length > 0 && call.args[0] === undefined
        );

        expect(badCalls.length).toBe(0);
    };

    const expectNoUndefinedAttrCalls = () => {
        const badCalls = attrSpy.calls.all().filter(
            call => call.args.length > 1 && call.args[1] === undefined
        );

        expect(badCalls.length).toBe(0);
    };

    beforeEach(() => {
        textSpy = spyOn($.fn, 'text').and.callThrough();
        attrSpy = spyOn($.fn, 'attr').and.callThrough();
    });

    it('admin/layouts/base clears lowercase & camelCase data-* attributes, preserves 0/false, escapes selectors, and updates positive values', done => {
        Espo.require(['views/admin/layouts/base'], BaseLayout => {
            const $fixture = $(
                '<div id="layout"><ul>' +
                '<li data-name="foo\'bar[0]" data-label="Old Label" data-custom-label="Old Custom" data-width-px="120" data-hidden="true">' +
                '<span class="label-value">Old Label</span>' +
                '<span class="customLabel-value">Old Custom</span>' +
                '<span class="widthPx-value">120</span>' +
                '<span class="hidden-value">true</span>' +
                '</li></ul></div>'
            );
            $fixture.find('li')
                .data('label', 'Old Label')
                .data('customLabel', 'Old Custom')
                .data('widthPx', 120)
                .data('hidden', true);
            $('body').append($fixture);

            try {
                const base = Object.create(BaseLayout.prototype);
                base.getEditAttributesModalViewOptions = () => ({});
                base.trigger = () => {};
                base.setIsChanged = () => {};
                base.createView = (n, v, o, cb) => cb({render: () => {}, close: () => {}});

                // Clear with undefined (both lowercase and camelCase) and verify falsy-defined 0 and false
                base.listenToOnce = (target, ev, cb) => cb({
                    label: undefined,
                    customLabel: undefined,
                    widthPx: 0,
                    hidden: false,
                });
                base.openEditDialog({name: "foo'bar[0]"});

                const $li = $fixture.find('li');
                expect($fixture.find('.label-value').text()).toBe('');
                expect($li.attr('data-label')).toBeUndefined();
                expect($li.data('label')).toBeNull();

                expect($fixture.find('.customLabel-value').text()).toBe('');
                expect($li.get(0).hasAttribute('data-custom-label')).toBe(false);
                expect($li.data('customLabel')).toBeNull();

                // Falsy-defined 0 and false must NOT be dropped by ??
                expect($fixture.find('.widthPx-value').text()).toBe('0');
                expect($li.attr('data-width-px')).toBe('0');
                expect($li.data('widthPx')).toBe(0);

                expect($fixture.find('.hidden-value').text()).toBe('false');
                expect($li.attr('data-hidden')).toBe('false');
                expect($li.data('hidden')).toBe(false);

                // Positive update
                base.listenToOnce = (target, ev, cb) => cb({customLabel: 'New Custom'});
                base.openEditDialog({name: "foo'bar[0]"});
                expect($fixture.find('.customLabel-value').text()).toBe('New Custom');
                expect($li.attr('data-custom-label')).toBe('New Custom');

                expectNoUndefinedTextCalls();
                expectNoUndefinedAttrCalls();
            } finally {
                $fixture.remove();
            }

            done();
        });
    });

    it('admin/layouts/grid clears panel label instead of no-op when panelName is undefined', done => {
        Espo.require(['views/admin/layouts/grid'], GridLayout => {
            const $panel = $('<ul><li data-number="0"><header><label>Old Panel</label><a data-action="edit-panel-label"></a></header><div class="well"></div></li></ul>');
            class TestGridLayout extends GridLayout {
                initialize() {}
            }
            const grid = new TestGridLayout();
            grid.$el = $panel;
            grid.panelsData = {'0': {}};
            grid.panelDataAttributeList = ['panelName'];
            grid.panelDataAttributesDefs = {};
            grid.panelDynamicLogicDefs = {};
            grid.setIsChanged = () => {};
            grid.createView = (n, v, o, cb) => cb({render: () => {}, close: () => {}});
            grid.listenTo = (target, ev, cb) => cb({panelName: undefined});

            const handler = grid.additionalEvents['click #layout a[data-action="edit-panel-label"]'];
            handler.call(grid, {target: $panel.find('a[data-action="edit-panel-label"]').get(0)});

            expect($panel.find('label').text()).toBe('');
            expectNoUndefinedTextCalls();
            done();
        });
    });

    it('fields/array handles undefined translatedOptions in both display and edit modes across label/style branches', done => {
        Espo.require(['views/fields/array'], ArrayFieldView => {
            const makeView = (overrides) => {
                const v = Object.create(ArrayFieldView.prototype);
                v.selected = ['opt1', '', undefined];
                v.translatedOptions = {opt1: undefined};
                v.styleMap = {};
                v.displayAsLabel = false;
                v.displayAsList = false;
                v.params = {};
                v.translate = (s) => s;
                Object.assign(v, overrides);
                return v;
            };

            // Default branch: opt1 falls back to 'opt1', '' becomes 'None', undefined becomes empty span without .text(undefined)
            const htmlDefault = makeView({}).getValueForDisplay();
            expect(htmlDefault).toContain('<span>opt1</span>');
            expect(htmlDefault).toContain('<span>None</span>');
            expect(htmlDefault).toContain('<span></span>');

            // displayAsLabel branch with undefined item
            const htmlLabel = makeView({displayAsLabel: true, selected: [undefined]}).getValueForDisplay();
            expect(htmlLabel).toContain('label-default');
            expect(htmlLabel).not.toContain('undefined');

            // styled branch with undefined item
            const htmlStyled = makeView({styleMap: {undefined: 'danger'}, selected: [undefined]}).getValueForDisplay();
            expect(htmlStyled).toContain('text-danger');
            expect(htmlStyled).not.toContain('undefined');

            // Display mode with translatedOptions === undefined must not throw
            expect(() => makeView({translatedOptions: undefined, selected: ['opt1', undefined]}).getValueForDisplay()).not.toThrow();

            // Edit mode getItemHtml must NOT throw when translatedOptions[value] is undefined or value is undefined
            const editView = makeView({translatedOptions: {opt1: undefined}});
            expect(() => editView.getItemHtml('opt1')).not.toThrow();
            expect(editView.getItemHtml('opt1')).toContain('opt1');

            // getItemHtml(undefined) must not throw with null translatedOptions and must not remap undefined to 'opt1'
            const nullTransView = makeView({translatedOptions: null});
            expect(() => nullTransView.getItemHtml(undefined)).not.toThrow();
            expect(nullTransView.getItemHtml(undefined)).toContain('data-value=""');
            expect(() => editView.getItemHtml(undefined)).not.toThrow();
            expect(editView.getItemHtml(undefined)).toContain('data-value=""');
            expect(editView.getItemHtml(undefined)).not.toContain('opt1');

            // Prototype keys ('constructor', 'toString') must NOT resolve to Object.prototype functions
            const protoView = makeView({
                selected: ['constructor', 'toString'],
                translatedOptions: {opt1: 'Option 1'},
            });
            const protoDisplayHtml = protoView.getValueForDisplay();
            expect(protoDisplayHtml).toBe('<span>constructor</span>, <span>toString</span>');
            expect(protoDisplayHtml).not.toContain('native code');

            const protoItemConstructor = protoView.getItemHtml('constructor');
            expect(protoItemConstructor).toContain('data-value="constructor"');
            expect(protoItemConstructor).toContain('<span class="text">constructor</span>');
            expect(protoItemConstructor).not.toContain('native code');

            const protoItemToString = protoView.getItemHtml('toString');
            expect(protoItemToString).toContain('data-value="toString"');
            expect(protoItemToString).toContain('<span class="text">toString</span>');
            expect(protoItemToString).not.toContain('native code');

            expectNoUndefinedTextCalls();
            expectNoUndefinedAttrCalls();
            done();
        });
    });

    it('fields/attachment-multiple and fields/file handle missing names across display/preview/box HTML', done => {
        Espo.require(['views/fields/attachment-multiple', 'views/fields/file'], (AttachmentMultipleView, FileView) => {
            const attView = Object.create(AttachmentMultipleView.prototype);
            attView.isDetailMode = () => true;
            attView.isListMode = () => false;
            attView.nameHash = {};
            attView.typeHashName = 'attachmentsTypes';
            attView.idsName = 'attachmentsIds';
            attView.showPreviews = false;
            attView.previewTypeList = [];
            attView.previewSize = 'medium';
            attView.getBasePath = () => '';
            attView.getDownloadUrl = (id) => '?entryPoint=download&id=' + id;
            attView.model = createModel({attachmentsIds: ['att1'], attachmentsTypes: {}});

            const displayHtml = attView.getValueForDisplay();
            expect(displayHtml).toContain('?entryPoint=download&amp;id=att1');
            expect(attView.getDetailPreview(undefined, 'text/plain', 'att1')).toBe('<span></span>');
            expect(attView.getBoxPreviewHtml(undefined, 'text/plain', undefined)).toBe('<span></span>');
            expect(attView.getBoxPreviewHtml(undefined, 'text/plain', 'att1')).toContain('<a href="?entryPoint=download&amp;id=att1"');

            // Image preview branches with undefined name must set alt="" / title="" without passing undefined to .attr()
            attView.previewTypeList = ['image/png'];
            attView.imageSizes = {small: [100, 100], medium: [200, 200]};
            attView.uploadedIdMap = {};
            attView.getImageUrl = (id) => '?entryPoint=image&id=' + id;
            const attEditImgHtml = attView.getEditPreview(undefined, 'image/png', 'img1');
            expect(attEditImgHtml).toContain('alt=""');
            expect(attEditImgHtml).toContain('title=""');
            const attDetailImgHtml = attView.getDetailPreview(undefined, 'image/png', 'img1');
            expect(attDetailImgHtml).toContain('alt=""');
            expect(attDetailImgHtml).toContain('title=""');

            const fileView = Object.create(FileView.prototype);
            fileView.showPreview = false;
            fileView.previewTypeList = ['image/png'];
            fileView.previewSize = 'small';
            fileView.imageSizes = {small: [100, 100]};
            fileView.mode = 'detail';
            fileView.MODE_LIST_LINK = 'listLink';
            fileView.isDetailMode = () => true;
            fileView.isListMode = () => false;
            fileView.params = {};
            fileView.nameName = 'fileName';
            fileView.typeName = 'fileType';
            fileView.idName = 'fileId';
            fileView.defaultType = 'text/plain';
            fileView.getBasePath = () => '';
            fileView.getImageUrl = (id) => '?entryPoint=image&id=' + id;
            fileView.getDownloadUrl = (id) => '?entryPoint=download&id=' + id;
            fileView.model = createModel({fileId: 'f1', fileName: undefined, fileType: 'text/plain'});

            expect(fileView.getBoxPreviewHtml(undefined, 'text/plain', undefined)).toBe('<span></span>');
            expect(fileView.getBoxPreviewHtml(undefined, 'text/plain', 'f1')).toContain('<a href="?entryPoint=download&amp;id=f1"');
            const fileDisplayHtml = fileView.getValueForDisplay();
            expect(fileDisplayHtml).toContain('href="?entryPoint=download&amp;id=f1"');
            expect(fileDisplayHtml).toContain('></a>');
            expect(fileDisplayHtml).not.toContain('undefined');

            // Non-image getDetailPreview must guard undefined and escape HTML consistently with attachment-multiple
            expect(fileView.getDetailPreview(undefined, 'text/plain', 'f1')).toBe('<span></span>');
            expect(fileView.getDetailPreview('<img onerror=1>', 'text/plain', 'f1')).toBe('<span>&lt;img onerror=1&gt;</span>');

            // Both alt="" and title="" on edit & detail image previews, plus MODE_LIST_LINK alt=""
            const fileEditImgHtml = fileView.getEditPreview(undefined, 'image/png', 'f1');
            expect(fileEditImgHtml).toContain('alt=""');
            expect(fileEditImgHtml).toContain('title=""');
            const fileDetailImgHtml = fileView.getDetailPreview(undefined, 'image/png', 'f1');
            expect(fileDetailImgHtml).toContain('alt=""');
            expect(fileDetailImgHtml).toContain('title=""');
            fileView.mode = fileView.MODE_LIST_LINK;
            const fileListLinkImgHtml = fileView.getDetailPreview(undefined, 'image/png', 'f1');
            expect(fileListLinkImgHtml).toContain('href="#Account/view/rec1"');
            expect(fileListLinkImgHtml).toContain('alt=""');

            expectNoUndefinedTextCalls();
            expectNoUndefinedAttrCalls();
            done();
        });
    });

    it('fields/link-multiple-with-columns handles null nameHash, missing name/id, and empty-string fallback consistently', done => {
        Espo.require(['views/fields/link-multiple-with-columns'], LinkMultipleColumnsView => {
            // Detail mode with nameHash = null and undefined id/name must not throw
            const detailView = Object.create(LinkMultipleColumnsView.prototype);
            detailView.nameHash = null;
            detailView.foreignScope = 'Contact';
            detailView.mode = 'detail';
            detailView.MODE_LIST = 'list';
            detailView.isDetailMode = () => false;
            detailView.columns = {};
            detailView.columnList = [];

            expect(() => detailView.getDetailLinkHtml(undefined, undefined)).not.toThrow();
            const emptyDetailHtml = detailView.getDetailLinkHtml(undefined, undefined);
            expect(emptyDetailHtml).not.toContain('undefined');
            expect(detailView.getDetailLinkHtml('rec42', '')).toContain('rec42');

            // Edit mode addLinkHtml falls back to id for both undefined and empty string ''
            // and handles enum/varchar/bool columns cleanly when id is undefined
            const $linkContainer = $('<div class="link-container"></div>');
            const editView = Object.create(LinkMultipleColumnsView.prototype);
            editView.$el = $('<div>').append($linkContainer);
            editView.isSearchMode = () => false;
            editView.COLUMN_TYPE_ENUM = 'enum';
            editView.COLUMN_TYPE_VARCHAR = 'varchar';
            editView.COLUMN_TYPE_BOOL = 'bool';
            editView.columnList = ['role', 'title', 'isPrimary'];
            editView.columns = {};
            editView.columnsDefs = {
                role: {type: 'enum', field: 'role', scope: 'Contact', options: ['', 'Admin']},
                title: {type: 'varchar', field: 'title', scope: 'Contact'},
                isPrimary: {type: 'bool', field: 'isPrimary', scope: 'Contact'},
            };
            editView.translate = (f) => f === 'title' ? undefined : f;
            editView.getLanguage = () => ({
                translateOption: (v) => v === '' ? undefined : v,
            });

            editView.addLinkHtml('rec42', undefined);
            editView.addLinkHtml('rec43', '');
            expect(() => editView.addLinkHtml(undefined, undefined)).not.toThrow();
            expect($linkContainer.find('.link-rec42 .link-item-name').text()).toContain('rec42');
            expect($linkContainer.find('.link-rec43 .link-item-name').text()).toContain('rec43');
            expect($linkContainer.find('.link-undefined').length).toBe(0);
            expect($linkContainer.children().length).toBe(3);
            const $undefItem = $linkContainer.children().eq(2);
            expect($undefItem.attr('data-id')).toBeUndefined();
            expect($undefItem.find('select[data-column="role"]').length).toBe(1);
            expect($undefItem.find('select[data-column="role"]').attr('data-id')).toBeUndefined();
            expect($undefItem.find('input[data-column="title"]').length).toBe(1);
            expect($undefItem.find('input[data-column="title"]').attr('data-id')).toBeUndefined();
            expect($undefItem.find('a[data-column="isPrimary"]').length).toBe(1);
            expect($undefItem.find('a[data-column="isPrimary"]').attr('data-id')).toBeUndefined();

            expectNoUndefinedTextCalls();
            expectNoUndefinedAttrCalls();
            done();
        });
    });

    it('crm campaign-log-record/fields/data handles Bounced with undefined stringData safely', done => {
        Espo.require(['crm:views/campaign-log-record/fields/data'], DataFieldView => {
            const view = Object.create(DataFieldView.prototype);
            view.translate = (s) => s;
            view.model = createModel({
                action: 'Bounced',
                stringData: undefined,
                stringAdditionalData: 'Hard',
            });

            const html = view.getValueForDisplay();
            expect(html).toContain('<s class="text-danger"></s>');
            expect(html).not.toContain('undefined');
            expectNoUndefinedTextCalls();
            done();
        });
    });

    it('helpers/list/misc/list-tree-draggable does not write literal "undefined" when mirror lacks data-title', done => {
        Espo.require(['helpers/list/misc/list-tree-draggable'], ListTreeDraggableHelper => {
            const container = document.createElement('div');
            document.body.appendChild(container);

            try {
                const helper = Object.create(ListTreeDraggableHelper.prototype);
                helper.view = {element: container};
                helper.init();

                const mirror = document.createElement('a');
                mirror.href = '#Category/view/1';
                const source = document.createElement('div');
                const originalSource = document.createElement('div');

                helper.draggable.trigger({
                    type: 'mirror:created',
                    mirror,
                    source,
                    originalSource,
                    sensorEvent: {clientX: 0, clientY: 0},
                });

                expect(mirror.innerText).toBe('');
                expect(mirror.textContent).toBe('');
                helper.destroy();
            } finally {
                container.remove();
            }

            done();
        });
    });

    it('ui/multi-select option_create handles missing data.input without calling .text(undefined)', done => {
        Espo.require(['ui/multi-select'], MultiSelect => {
            const input = document.createElement('input');
            document.body.appendChild(input);

            try {
                MultiSelect.init(input, {
                    items: [],
                    allowCustomOptions: true,
                    create: (v) => ({value: v, text: v}),
                });

                const selectize = input.selectize;
                expect(selectize).toBeTruthy();

                const html = selectize.settings.render.option_create({});
                expect(html).toContain('<span class="text-bold"></span>');
                expect(html).not.toContain('undefined');

                expect(() => selectize.settings.render.option_create(null)).not.toThrow();
                expect(selectize.settings.render.option_create(null)).toContain('<span class="text-bold"></span>');
                expect(() => selectize.settings.render.option_create(undefined)).not.toThrow();
                expect(selectize.settings.render.option_create(undefined)).toContain('<span class="text-bold"></span>');

                expectNoUndefinedTextCalls();
                selectize.destroy();
            } finally {
                input.remove();
            }

            done();
        });
    });

    it('email-account/fields/folders handles missing item id and name without literal "undefined"', done => {
        Espo.require(['views/email-account/fields/folders'], FoldersFieldView => {
            const view = Object.create(FoldersFieldView.prototype);
            view.noFolderMap = false;
            view.folderDataList = [{}, {id: 'f1', name: 'Inbox'}];
            view.getItemMappedFolderId = () => null;
            view.translatedOptions = null;
            view.params = {};

            const html = view.getItemHtml('INBOX');
            const wrapper = document.createElement('div');
            wrapper.innerHTML = html;
            const options = wrapper.querySelectorAll('select option');

            // Option 0 is empty placeholder, option 1 is {}, option 2 is {id: 'f1', name: 'Inbox'}
            expect(options.length).toBe(3);
            expect(options[1].value).toBe('');
            expect(options[1].text).toBe('');
            expect(options[2].value).toBe('f1');
            expect(options[2].text).toBe('Inbox');
            done();
        });
    });

    it('external-account/index, import/step1, and import/step2 clear/render empty text safely on undefined values', done => {
        Espo.require([
            'views/external-account/index',
            'views/import/step1',
            'views/import/step2',
        ], (ExternalAccountIndex, Step1ImportView, Step2ImportView) => {
            // external-account/index renderHeader
            const $headerFixture = $('<div id="external-account-header">Stale Integration</div>');
            $('body').append($headerFixture);
            try {
                const extView = Object.create(ExternalAccountIndex.prototype);
                extView.id = 'ext1';
                extView.integration = undefined;
                extView.renderHeader();
                expect($headerFixture.text()).toBe('');
            } finally {
                $headerFixture.remove();
            }

            // import/step1 setFileName
            const step1 = Object.create(Step1ImportView.prototype);
            step1.$el = $('<div><span class="import-file-name">old.csv</span><span class="import-file-info">10 KB</span></div>');
            step1.setFileName(undefined);
            expect(step1.$el.find('.import-file-name').text()).toBe('');

            // import/step2 ragged CSV row (d.name === undefined)
            const $mappingFixture = $('<div id="mapping-container"></div>');
            $('body').append($mappingFixture);
            try {
                const step2 = Object.create(Step2ImportView.prototype);
                step2.$el = $('<div>');
                step2.formData = {headerRow: true, action: 'create'};
                step2.mapping = [{name: undefined, value: 'extra-col-value'}];
                step2.translate = (s) => s;
                step2.getFieldDropdown = () => $('<select></select>');
                step2.afterRender();

                const $cells = $mappingFixture.find('tbody tr').eq(1).find('td');
                expect($cells.eq(0).text()).toBe('');
                expect($cells.eq(2).text()).toBe('extra-col-value');
            } finally {
                $mappingFixture.remove();
            }

            expectNoUndefinedTextCalls();
            done();
        });
    });

    it('scheduled-job/list handles null/missing cronMessage fields and independently guards isRemoved and null element', done => {
        Espo.require(['views/scheduled-job/list', 'ajax'], (ScheduledJobListView, Ajax) => {
            const resolvers = [];
            const reqSpy = spyOn(Ajax, 'getRequest').and.callFake(
                () => new Promise(resolve => { resolvers.push(resolve); })
            );

            // Bypass parent ListView.afterRender() since we test ScheduledJobListView's own cronMessage block
            spyOn(Object.getPrototypeOf(ScheduledJobListView.prototype), 'afterRender').and.stub();

            const makeContainer = () => {
                const el = document.createElement('div');
                el.innerHTML = '<div class="list-container"></div>';
                return el;
            };

            const makeListView = (el, transformSpy) => {
                const view = Object.create(ScheduledJobListView.prototype);
                view.element = el;
                view.isRemoved = () => false;
                view.getHelper = () => ({transformMarkdownText: transformSpy});
                return view;
            };

            // Case 1: Live view with null cronMessage payload
            const liveContainer = makeContainer();
            const liveTransformSpy = jasmine.createSpy('liveTransform').and.callFake(s => s);
            const liveView = makeListView(liveContainer, liveTransformSpy);
            liveView.afterRender();
            expect(reqSpy).toHaveBeenCalledWith('Admin/action/cronMessage');

            // Case 2: isRemoved() === true while element is STILL attached (guards against stale DOM writes)
            const removedContainer = makeContainer();
            const removedTransformSpy = jasmine.createSpy('removedTransform').and.callFake(s => s);
            const removedView = makeListView(removedContainer, removedTransformSpy);
            removedView.afterRender();
            removedView.isRemoved = () => true;

            // Case 3: isRemoved() === false while element becomes null before resolve (guards null dereference)
            const detachedContainer = makeContainer();
            const detachedTransformSpy = jasmine.createSpy('detachedTransform').and.callFake(s => s);
            const detachedView = makeListView(detachedContainer, detachedTransformSpy);
            detachedView.afterRender();
            detachedView.element = null;

            resolvers[0](null);
            resolvers[1]({message: 'stale msg', command: 'stale cmd'});
            resolvers[2]({message: 'detached msg', command: 'detached cmd'});

            setTimeout(() => {
                expect(liveTransformSpy).toHaveBeenCalledWith('', {linksInNewTab: true});
                expect(liveContainer.querySelector('.cronjob .message').innerHTML).toBe('');
                expect(liveContainer.querySelector('.cronjob .command').innerText).toBe('');

                expect(removedTransformSpy).not.toHaveBeenCalled();
                expect(removedContainer.querySelector('.cronjob .message').innerHTML).not.toContain('stale msg');
                expect(removedContainer.querySelector('.cronjob .command').innerText).not.toContain('stale cmd');

                expect(detachedTransformSpy).not.toHaveBeenCalled();
                expect(detachedContainer.querySelector('.cronjob .message').innerHTML).not.toContain('detached msg');
                expect(detachedContainer.querySelector('.cronjob .command').innerText).not.toContain('detached cmd');
                done();
            }, 0);
        });
    });
});
