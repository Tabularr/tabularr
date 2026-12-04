/**
 * Tests for templates.js: entering and leaving the Templates view, Customize, and Add to Preset.
 * The browser it draws is tested in preset-browser.test.js.
 *
 * Mirrors: web/assets/js/app/templates.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {addSelectedTemplates, customizeSelectedTemplate, enterTemplatesView, leaveTemplatesView, openTemplate, searchTemplates, toggleTemplateCheck, toggleTemplateMultiSelect} from 'app/templates';
import {resetOnlinePresets} from 'app/online-presets';
import {resetPresetBrowsers} from 'app/preset-browser';
import {appState} from 'app/state';
import {presetBrowserHtml} from './support/preset-browser-dom.js';

const settle = async () => { for (let i = 0; i < 5; i++) { await Promise.resolve(); await new Promise((done) => setTimeout(done)); } };

beforeEach(() => {
    resetOnlinePresets();
    resetPresetBrowsers();
    appState.templateSearch = {column: '', filter: '', style: ''};
    appState.templateImportIds = {column: [], filter: [], style: []};
    appState.templateMultiSelect = {column: false, filter: false, style: false};
    vi.stubGlobal('fetch', vi.fn(async () => ({ok: true, status: 200, json: async () => ({ok: true, data: {details: {size: 1, columns: [], marks: [], rules: [], also: '', headers: [], lines: [], file: '{}'}, preview: null}})})));
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('leaveTemplatesView()', () => {
    it('sets builder view back to default', () => {
        const modal = document.createElement('dialog');
        modal.id = 'column-builder-modal';
        document.body.appendChild(modal);

        window.appState.columnBuilderView = 'templates';
        window.appState._columnBuilderStash = [{key: 'file.filename'}];

        leaveTemplatesView('column');

        expect(window.appState.columnBuilderView).toBe('default');

        document.body.removeChild(modal);
    });

    it('does nothing when no stash exists', () => {
        window.appState.columnBuilderView = 'templates';
        window.appState._columnBuilderStash = null;

        expect(() => leaveTemplatesView('column')).not.toThrow();
    });
});

describe('enterTemplatesView()', () => {
    it('draws nothing after Cancel while templates are loading', async () => {
        document.body.innerHTML = presetBrowserHtml('column');
        document.getElementById('column-builder-modal').dataset.view = 'default';
        appState.columnTemplatesLoaded = false;
        appState.columnBuilderColumns = [{key: 'file.filename'}];
        appState._selectedTemplateId.column = null;
        let completeFetch;
        vi.stubGlobal('fetch', vi.fn(() => new Promise((resolve) => {
            completeFetch = resolve;
        })));

        const entering = enterTemplatesView('column');
        leaveTemplatesView('column');
        completeFetch({ok: true, status: 200, json: async () => ({data: [{id: 'late', name: 'Late', category: 'A', description: '', keywords: [], config: [], card: null}]})});
        await entering;

        expect(appState.columnBuilderView).toBe('default');
        expect(appState._selectedTemplateId.column).toBeNull();
        expect(document.getElementById('column-builder-templates-list').textContent).not.toContain('Late');
    });
});

describe('customizeSelectedTemplate()', () => {
    beforeEach(() => {
        document.body.innerHTML = presetBrowserHtml('column');
        document.getElementById('column-builder-name').value = 'Default columns';
        document.getElementById('column-builder-preset-id').value = '44';
        appState.columnTemplatesLoaded = true;
        window.appState.presetTemplates = {
            column: [{id: 'portable', name: 'Portable columns', category: 'A', description: '', keywords: [], config: [{key: 'plex_title.title', label: 'Plex title'}], card: null}],
            filter: [],
            style: [],
        };
    });

    it('loads the open template as a new draft rather than keeping the earlier preset', async () => {
        openTemplate('column', 'portable');
        await settle();
        customizeSelectedTemplate('column');

        expect(document.getElementById('column-builder-preset-id').value).toBe('');
        expect(document.getElementById('column-builder-name').value).toBe('Portable columns');
        expect(window.appState.columnBuilderColumns).toMatchObject([{key: 'plex_title.title'}]);
        expect(window.appState.columnBuilderDirty).toBe(true);
    });
});

describe.each(['column', 'filter', 'style'])('Customize of a %s template', (type) => {
    const config = {column: [{key: 'file.filename'}], filter: {rules: [], additional_files: ''}, style: {styles: []}}[type];

    beforeEach(() => {
        document.body.innerHTML = presetBrowserHtml(type);
        appState[type + 'TemplatesLoaded'] = true;
        window.appState.presetTemplates = {column: [], filter: [], style: []};
        window.appState.presetTemplates[type] = [{id: 'described', name: 'Described', category: 'A', description: 'Shows what the template shows.', keywords: [], config, card: null}];
    });

    it("gives the draft the template's description", async () => {
        openTemplate(type, 'described');
        await settle();
        customizeSelectedTemplate(type);

        expect(document.getElementById(`${type}-builder-description`).value).toBe('Shows what the template shows.');
    });
});

describe.each(['column', 'filter', 'style'])('%s Add to Preset', (type) => {
    const buffers = {column: 'columnBuilderColumns', filter: 'filterBuilderRules', style: 'styleBuilderRules'};
    const row = (field) => ({
        column: {key: 'file.' + field},
        filter: {source: 'file', field, operator: 'contains', values: ['x'], connector: 'and'},
        style: {columns: [{source: 'file', field}], operator: 'contains', values: ['x'], when: [], enabled: true, id: field,
            decoration: {icon: 'fa-star', iconColor: '', borderColor: '', fillColor: '', textColor: '', iconOnly: false}},
    })[type];
    const config = (field) => ({column: [row(field)], filter: {rules: [row(field)]}, style: {styles: [row(field)]}})[type];
    const add = () => document.getElementById(`${type}-builder-templates-add`);

    beforeEach(async () => {
        document.body.innerHTML = presetBrowserHtml(type);
        appState._fieldPopulationFetching = new Set();
        appState[type + 'BuilderDirty'] = false;
        appState[type + 'TemplatesLoaded'] = true;
        appState.presetTemplates[type] = [
            {id: 'one', name: 'One', category: 'A', description: '', keywords: [], config: config('file_size'), card: null},
            {id: 'two', name: 'Two', category: 'A', description: '', keywords: [], config: config('file_extension'), card: null},
        ];
        appState[buffers[type]] = [row('filename')];
        appState._selectedTemplateId[type] = null;
        await enterTemplatesView(type);
    });

    it('waits until the person opens or checks a template', async () => {
        expect(add().hidden).toBe(true);
        searchTemplates(type, 'one');
        addSelectedTemplates(type);
        expect(document.getElementById(`${type}-builder-modal`).dataset.view).toBe('templates');
        openTemplate(type, 'two');
        await settle();
        expect([add().hidden, add().disabled]).toEqual([false, false]);
    });

    it('adds the open template after the rows the builder held, as an unsaved edit', async () => {
        openTemplate(type, 'one');
        await settle();
        addSelectedTemplates(type);

        const fields = appState[buffers[type]].map((item) => type === 'column' ? item.key.slice(5) : type === 'filter' ? item.field : item.columns[0].field);
        expect(fields).toEqual(['filename', 'file_size']);
        expect(document.getElementById(`${type}-builder-modal`).dataset.view).toBe('default');
        expect(appState[type + 'BuilderDirty']).toBe(true);
        expect(document.getElementById(`${type}-builder-status`).textContent).toMatch(/^1.\w+ added\. Save to keep the change\./);
    });

    it('adds every checked template with Select Multiple on', () => {
        toggleTemplateMultiSelect(type);
        expect(add().disabled).toBe(true);
        toggleTemplateCheck(type, 'one');
        toggleTemplateCheck(type, 'two');
        expect(add().disabled).toBe(false);
        addSelectedTemplates(type);

        expect(appState[buffers[type]]).toHaveLength(3);
    });
});
