import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {appState} from 'app/state';
import {importTemplates, templateImportIsBusy} from 'app/template-import';
import {importSelectedTemplates, leaveTemplatesView, openTemplate, toggleTemplateMultiSelect} from 'app/templates';
import {resetPresetBrowsers} from 'app/preset-browser';
import {presetBrowserHtml} from './support/preset-browser-dom.js';

function response(data, ok = true) {
    return {ok, headers: new Headers({'content-type': 'application/json'}),
        json: async () => data};
}

beforeEach(() => {
    appState.templateImportIds = {column: [], filter: [], style: []};
    appState.templateMultiSelect = {column: false, filter: false, style: false};
    appState.templateSearch = {column: '', filter: '', style: ''};
    appState._selectedTemplateId = {column: null, filter: null, style: null};
    appState.presetTemplates = {column: [], filter: [], style: []};
    resetPresetBrowsers();
});
afterEach(() => vi.restoreAllMocks());

describe.each(['column', 'filter', 'style'])('%s bulk template import', (type) => {
    const config = type === 'style' ? {version: 1, styles: [{source: 'file', field: 'filename'}]}
        : type === 'column' ? [{key: 'file.filename'}]
            : {rules: [{source: 'file', field: 'filename', operator: 'contains', values: ['test']}], additional_files: 'title'};
    let presets;
    beforeEach(() => {
        document.body.innerHTML = presetBrowserHtml(type) + '<input id="column-preset-id" value="7"><input id="preset-id" value="7">';
        document.getElementById(`${type}-builder-name`).value = 'Original draft';
        // The buffers here are bare ids, which the builder's own rows never draw.
        document.getElementById(`${type}-builder-rows`).remove();
        appState[type + 'TemplatesLoaded'] = true;
        presets = [{id: '7', name: 'Test', columns: [], rules: [], config: {styles: []}}];
        appState[type + 'Presets'] = presets;
        appState.columnBuilderMode = 'edit';
        appState.filterBuilderMode = 'edit';
        appState.currentColumnPresetId = '7';
        appState.currentFilterPresetId = '7';
        appState.activeStylePresetIds = ['7'];
        window.mediaUiBootstrap.currentColumnPresetId = '7';
        window.mediaUiBootstrap.currentFilterPresetId = '7';
        window.mediaUiBootstrap.activeStylePresetIds = ['7'];
        appState.presetTemplates[type] = ['a', 'b', 'c'].map(id => ({id, name: 'Test', description: 'Template ' + id + ' described.', config}));
        appState.templateImportIds[type] = ['a', 'b'];
        appState.templateMultiSelect[type] = true;
    });

    function savedResponse() {
        const id = String(presets.length + 7);
        presets = [...presets, {id, name: 'Test (' + (presets.length) + ')'}];
        return response({ok: true, data: {presets, saved_preset_id: id}});
    }

    it('saves checked templates as new presets, preserving the draft and active selections', async () => {
        const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async () => savedResponse());
        await importSelectedTemplates(type);

        expect(fetchMock).toHaveBeenCalledTimes(2);
        const configKey = {column: 'columns_json', filter: 'rules_json', style: 'config_json'}[type];
        for (const [i, call] of fetchMock.mock.calls.entries()) {
            expect(call[0]).toBe(`/ui/media/${type}-presets/save`);
            const payload = new URLSearchParams(call[1].body);
            expect(payload.get('preset_id')).toBe('');
            expect(payload.get('name')).toBe(`Test (${i + 1})`);
            // A preset copied from a template takes its description.
            expect(payload.get('description')).toBe(`Template ${['a', 'b'][i]} described.`);
            // A filter template's rules and its default Also Show mode save as two fields.
            expect(JSON.parse(payload.get(configKey))).toEqual(type === 'filter' ? config.rules : config);
            expect(payload.get('additional_files')).toBe(type === 'filter' ? 'title' : null);
        }
        expect(appState[type + 'Presets']).toHaveLength(3);
        expect(window.mediaUiBootstrap[type + 'Presets']).toHaveLength(3);
        expect(appState.templateImportIds[type]).toEqual([]);
        expect(appState.currentColumnPresetId).toBe('7');
        expect(appState.currentFilterPresetId).toBe('7');
        expect(appState.activeStylePresetIds).toEqual(['7']);
        expect(window.mediaUiBootstrap.currentColumnPresetId).toBe('7');
        expect(window.mediaUiBootstrap.currentFilterPresetId).toBe('7');
        expect(window.mediaUiBootstrap.activeStylePresetIds).toEqual(['7']);
        expect(document.getElementById(`${type}-builder-preset-id`).value).toBe('7');
        expect(document.getElementById(`${type}-builder-name`).value).toBe('Original draft');
        expect(document.getElementById(`${type}-builder-modal`).dataset.view).toBe('default');
        expect(document.getElementById(`${type}-builder-templates-status`).textContent).toBe('2 presets imported.');
    });

    it('keeps failed and unattempted selections for retry without repeating successful imports', async () => {
        appState.templateImportIds[type] = ['a', 'b', 'c'];
        const fetchMock = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(savedResponse())
            .mockResolvedValueOnce(response({ok: false, error: 'Database unavailable.'}, false));
        await importSelectedTemplates(type);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(appState.templateImportIds[type]).toEqual(['b', 'c']);
        expect(document.getElementById(`${type}-builder-modal`).dataset.view).toBe('templates');
        expect(document.getElementById(`${type}-builder-templates-status`).textContent).toContain('1 preset imported.');
        expect(document.getElementById(`${type}-builder-templates-status`).textContent).toContain('Database unavailable.');
        fetchMock.mockImplementation(async () => savedResponse());
        await importSelectedTemplates(type);
        expect(fetchMock).toHaveBeenCalledTimes(4);
        expect(appState[type + 'Presets']).toHaveLength(4);
        expect(appState.templateImportIds[type]).toEqual([]);
    });

    it('prevents duplicate submissions and keeps editing controls disabled during the request', async () => {
        let complete;
        const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementationOnce(() => new Promise(resolve => {complete = resolve;}))
            .mockImplementation(async () => savedResponse());
        const pending = importSelectedTemplates(type);
        expect(templateImportIsBusy(type)).toBe(true);
        expect(document.getElementById(`${type}-builder-templates-import`).getAttribute('aria-busy')).toBe('true');
        expect(document.getElementById(`${type}-builder-templates-back`).disabled).toBe(true);
        expect(document.getElementById(`${type}-builder-templates-selection-mode`).disabled).toBe(true);
        expect(document.querySelector(`#${type}-builder-templates-list .preset-browser-open`).disabled).toBe(true);
        await importSelectedTemplates(type);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        toggleTemplateMultiSelect(type);
        expect(appState.templateMultiSelect[type]).toBe(true);
        expect(appState.templateImportIds[type]).toEqual(['a', 'b']);
        complete(savedResponse());
        await pending;
        expect(templateImportIsBusy(type)).toBe(false);
        expect(document.getElementById(`${type}-builder-templates-import`).hasAttribute('aria-busy')).toBe(false);
        expect(document.getElementById(`${type}-builder-templates-back`).disabled).toBe(false);
        expect(document.getElementById(`${type}-builder-templates-selection-mode`).disabled).toBe(false);
    });

    it('reports a network interruption without losing pending selections', async () => {
        vi.spyOn(globalThis, 'fetch').mockRejectedValue(new Error('Network failure'));
        await importSelectedTemplates(type);
        expect(appState.templateImportIds[type]).toEqual(['a', 'b']);
        expect(document.getElementById(`${type}-builder-templates-status`).textContent).toContain('Tabularr’s server could not be reached. Check that Tabularr is still running and that this computer can reach it, then try again.');
        expect(templateImportIsBusy(type)).toBe(false);
    });

    it('does not mistake an HTML response for a confirmed save', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response('<p>Sign in</p>', {headers: {'Content-Type': 'text/html'}}));
        await importTemplates(type, appState.templateImportIds[type]);
        expect(appState.templateImportIds[type]).toEqual(['a', 'b']);
        expect(document.getElementById(`${type}-builder-templates-status`).textContent).toContain('0 presets imported.');
    });

    it('restores the earlier editor buffer when leaving after import', async () => {
        const field = {column: 'columnBuilderColumns', filter: 'filterBuilderRules', style: 'styleBuilderRules'}[type];
        appState['_' + type + 'BuilderStash'] = [{id: 'original'}];
        appState[field] = [{id: 'preview'}];
        vi.spyOn(globalThis, 'fetch').mockImplementation(async () => savedResponse());
        await importSelectedTemplates(type);
        leaveTemplatesView(type);
        expect(appState[field]).toEqual([{id: 'original'}]);
    });

    it('imports only the open template without checking it in the default mode', async () => {
        appState.templateMultiSelect[type] = false;
        appState.templateImportIds[type] = [];
        appState.presetTemplates[type][2].name = 'Highlighted';
        vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(response({ok: true, data: {details: {size: 1, columns: [], marks: [], rules: [], also: '', headers: [], lines: [], file: '{}'}, preview: null}}));
        openTemplate(type, 'c');
        await new Promise((done) => setTimeout(done));
        vi.restoreAllMocks();
        const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async () => savedResponse());
        await importSelectedTemplates(type);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(new URLSearchParams(fetchMock.mock.calls[0][1].body).get('name')).toBe('Highlighted');
        expect(appState.templateImportIds[type]).toEqual([]);
        expect(document.getElementById(`${type}-builder-modal`).dataset.view).toBe('default');
    });

    it('does not import when no template matches the current search in default mode', async () => {
        appState.templateMultiSelect[type] = false;
        const fetchMock = vi.spyOn(globalThis, 'fetch');
        await importSelectedTemplates(type);
        expect(fetchMock).not.toHaveBeenCalled();
    });
});
