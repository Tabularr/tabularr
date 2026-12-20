/**
 * Tests for presets.js. IsColumnBuilderOpen, closePresetDropdown.
 *
 * Mirrors: web/assets/js/app/presets.js
 */

import {readFileSync} from 'node:fs';
import path from 'node:path';
import { afterEach, describe, it, expect, vi } from 'vitest';
import {
    collectFilterParams,
    closePresetDropdown,
    fetchTable,
    hasActiveAggregateComparison,
    initLibraryPresetCombo,
    isColumnBuilderOpen,
    renderColumnPresetSelect,
    renderFilterPresetSelect,
    renderLibraryPresetSelect,
    selectColumnPreset,
} from 'app/presets';
import {createComboBox} from 'app/combobox';
import {clearColumnDraft, columnDraftHeld, setTabColumns, tabColumns, withHighlightToggled} from 'app/column-draft';
import {getCombobox} from 'app/combobox';
import {getDescriptors} from 'app/control-registry';

describe('folder navigation titles', () => {
    it('updates the title after writing the shareable path and when clearing it', () => {
        const previousHtmx = window.htmx;
        window.htmx = undefined;
        const descriptors = getDescriptors();
        const previous = descriptors.slice();
        descriptors.splice(0, descriptors.length, {
            key: 'path', domId: 'filter-path', queryParam: 'path', default: '', inShareableUrl: true,
            settingKey: null, scope: 'transient', gate: null, multiValue: false,
        });
        document.body.innerHTML = '<div id="media-table-wrapper"></div><input id="filter-path" value="/tv/Season 01">';
        try {
            fetchTable();
            expect(new URLSearchParams(location.search).get('path')).toBe('/tv/Season 01');
            expect(document.title).toBe('Season 01 - Tabularr');

            document.getElementById('filter-path').value = '';
            fetchTable();
            expect(document.title).toBe('Tabularr');
        } finally {
            document.body.innerHTML = '';
            descriptors.splice(0, descriptors.length, ...previous);
            window.htmx = previousHtmx;
            history.replaceState({}, '', '/media');
        }
    });
});

describe('table fetch history', () => {
    /**
     * The library, style and column controls stay out of the URL, so a switch of one leaves
     * the URL as it was, and a pushed entry made Back a step that restored nothing.
     */
    it.each([
        ['library', 'filter-library-ids', 'library_ids'],
        ['style', 'style-preset-ids', 'style_preset_ids'],
        ['column', 'column-preset-id', 'column_preset_id'],
    ])('replaces the entry on a %s switch and pushes on a folder change', (_name, domId, queryParam) => {
        const previousHtmx = window.htmx;
        window.htmx = undefined;
        const descriptors = getDescriptors();
        const previous = descriptors.slice();
        descriptors.splice(0, descriptors.length, {
            key: 'path', domId: 'filter-path', queryParam: 'path', default: '', inShareableUrl: true,
            settingKey: null, scope: 'transient', gate: null, multiValue: false,
        }, {
            key: queryParam, domId, queryParam, default: '', inShareableUrl: false,
            settingKey: null, scope: 'persistent', gate: null, multiValue: false,
        });
        document.body.innerHTML = '<div id="media-table-wrapper"></div>'
            + `<input id="filter-path" value="/tv/Anime"><input id="${domId}" value="1">`;
        try {
            fetchTable();
            const entries = history.length;

            document.getElementById(domId).value = '6';
            fetchTable();
            expect(history.length).toBe(entries);
            expect(new URLSearchParams(location.search).get('path')).toBe('/tv/Anime');

            document.getElementById('filter-path').value = '/tv/Kids';
            fetchTable();
            expect(history.length).toBe(entries + 1);
        } finally {
            document.body.innerHTML = '';
            descriptors.splice(0, descriptors.length, ...previous);
            window.htmx = previousHtmx;
            history.replaceState({}, '', '/media');
        }
    });
});

describe('the order of the folders', () => {
    /** An open view in that order goes on with the values it has, and a new order waits for its own. */
    it.each([['audio.format', '1'], ['file.file_size', null], ['', null]])('goes with the request, and says whether the table shows it: %s', (shown, held) => {
        document.body.innerHTML = `<div id="media-table-wrapper"><div class="virtual-table-shell" data-view="folder" data-folder-sort="${shown}"></div></div>`
            + '<input id="filter-folder-sort" value="audio.format"><input id="filter-folder-dir" value="desc">';
        const params = collectFilterParams();
        document.body.innerHTML = '';

        expect([params.get('folder_sort'), params.get('folder_dir'), params.get('folder_sort_held')]).toEqual(['audio.format', 'desc', held]);
    });
});

describe('the sort each history entry records', () => {
    /**
     * The URL leaves the sort out, so the entry's state is the only record of it. A header
     * click replaces the entry it sorts, and a folder change pushes one carrying the sort it
     * opened in, so Forward returns to the newer sort rather than the saved default.
     */
    it('writes the sort into the entry a fetch replaces and the one it pushes', () => {
        const previousHtmx = window.htmx;
        window.htmx = undefined;
        const descriptors = getDescriptors();
        const previous = descriptors.slice();
        descriptors.splice(0, descriptors.length, {
            key: 'path', domId: 'filter-path', queryParam: 'path', default: '', inShareableUrl: true,
            settingKey: null, scope: 'transient', gate: null, multiValue: false,
        });
        document.body.innerHTML = '<div id="media-table-wrapper"></div><input id="filter-path" value="/tv/Anime">'
            + '<input id="filter-sort" value="filename"><input id="filter-dir" value="asc">';
        try {
            fetchTable();
            document.getElementById('filter-sort').value = 'size';
            document.getElementById('filter-dir').value = 'desc';
            const entries = history.length;
            fetchTable();
            expect(history.length).toBe(entries);
            expect(history.state).toEqual({sort: 'size', dir: 'desc', postersSort: '', postersDir: '', folderSort: '', folderDir: ''});

            document.getElementById('filter-path').value = '/tv/Kids';
            fetchTable();
            expect(history.length).toBe(entries + 1);
            expect(history.state).toEqual({sort: 'size', dir: 'desc', postersSort: '', postersDir: '', folderSort: '', folderDir: ''});
        } finally {
            document.body.innerHTML = '';
            descriptors.splice(0, descriptors.length, ...previous);
            window.htmx = previousHtmx;
            history.replaceState({}, '', '/media');
        }
    });
});

// selectColumnPreset ends in onColumnPresetChange(), which kicks off a table
// fetch. Stub the detail-panel module so these tests stay network-free.
vi.mock('app/detail-panel', () => ({
    clearDetailSelectionForTableReload: vi.fn(),
    onColumnPresetChange: vi.fn(),
}));

describe('library selection modes', () => {
    /** Renders the library menu against its canonical hidden input. */
    function renderLibraryCombo(multiSelect) {
        document.body.innerHTML = '<input id="filter-library-ids" value="1"><div id="library-preset-combo"></div>';
        window.mediaUiBootstrap = {};
        const combo = createComboBox({
            container: document.getElementById('library-preset-combo'),
            options: [
                {value: '__all__', label: 'All Libraries'},
                {value: '1', label: 'Movies'},
                {value: '2', label: 'Shows'},
            ],
            selectedValue: multiSelect ? ['1'] : '1',
            multiSelect,
            closeOnSelect: !multiSelect,
            clearValue: '__all__',
            registryId: 'library-preset-combo',
        });
        initLibraryPresetCombo();
        return combo;
    }

    it('replaces the active library and closes the menu in single selection mode', () => {
        const combo = renderLibraryCombo(false);
        const input = document.querySelector('#library-preset-combo .combobox-input');
        input.click();
        document.querySelector('#library-preset-combo [data-value="2"]').click();

        expect(document.getElementById('filter-library-ids').value).toBe('2');
        expect(input.getAttribute('aria-expanded')).toBe('false');
        renderLibraryPresetSelect();
        expect(combo.getValue()).toBe('2');
        expect(input.value).toBe('Shows');

        input.click();
        document.querySelector('#library-preset-combo [data-value="__all__"]').click();
        expect(document.getElementById('filter-library-ids').value).toBe('');
        renderLibraryPresetSelect();
        expect(combo.getValue()).toBe('__all__');
        expect(input.value).toBe('All Libraries');
        combo.destroy();
        document.body.innerHTML = '';
    });

    it('keeps multiple libraries selected and the menu open when enabled', () => {
        const combo = renderLibraryCombo(true);
        const input = document.querySelector('#library-preset-combo .combobox-input');
        input.click();
        document.querySelector('#library-preset-combo [data-value="2"]').click();

        expect(document.getElementById('filter-library-ids').value).toBe('1,2');
        expect(input.getAttribute('aria-expanded')).toBe('true');
        renderLibraryPresetSelect();
        expect(combo.getValue()).toEqual(['1', '2']);
        combo.destroy();
        document.body.innerHTML = '';
    });

    /** Fills the filters a library switch may drop, under a folder of the Movies library. */
    function addFilters() {
        document.body.insertAdjacentHTML('beforeend', '<input id="filter-path" value="/media/Movies">'
            + '<input id="path-nav-input" value="/media/Movies">'
            + '<input id="filter-q" value="dune"><input id="top-search" value="dune">'
            + '<input id="preset-id" value="7"><input id="filter-preset-id" value="7">');
        window.appState.filterLookupData = {libraries: [
            {id: 1, root_paths: ['/media/Movies']},
            {id: 2, root_paths: ['/media/Shows']},
        ]};
        window.appState.filterPresets = [{id: '7', name: 'Big files', rules: []}];
    }

    afterEach(() => {
        window.appState.filterLookupData = {libraries: [], mediamanager_tags: [], mediamanager_custom_formats: []};
        window.appState.jumpKeepsFilterPreset = true;
        window.appState.filterPresets = [];
    });

    /**
     * A library switch is a jump that keeps the chosen library. It drops the search, keeps
     * the preset by default and drops a folder outside the new library.
     */
    it('jumps on a switch, keeping the chosen library and the preset', () => {
        const combo = renderLibraryCombo(false);
        addFilters();
        document.querySelector('#library-preset-combo .combobox-input').click();
        document.querySelector('#library-preset-combo [data-value="2"]').click();

        expect(document.getElementById('filter-library-ids').value).toBe('2');
        expect(document.getElementById('filter-path').value).toBe('');
        expect(document.getElementById('path-nav-input').value).toBe('');
        expect(document.getElementById('filter-q').value).toBe('');
        expect(document.getElementById('top-search').value).toBe('');
        expect(document.getElementById('preset-id').value).toBe('7');
        combo.destroy();
        document.body.innerHTML = '';
    });

    it('drops the preset on a switch with Keep Filter Preset off', () => {
        const combo = renderLibraryCombo(false);
        addFilters();
        window.appState.jumpKeepsFilterPreset = false;
        document.querySelector('#library-preset-combo .combobox-input').click();
        document.querySelector('#library-preset-combo [data-value="2"]').click();

        expect(document.getElementById('preset-id').value).toBe('__none__');
        combo.destroy();
        document.body.innerHTML = '';
    });

    it('keeps a folder inside the library switched to', () => {
        const combo = renderLibraryCombo(false);
        document.getElementById('filter-library-ids').value = '2';
        combo.setValue('2', true);
        addFilters();
        document.querySelector('#library-preset-combo .combobox-input').click();
        document.querySelector('#library-preset-combo [data-value="1"]').click();

        expect(document.getElementById('filter-library-ids').value).toBe('1');
        expect(document.getElementById('path-nav-input').value).toBe('/media/Movies');
        expect(document.getElementById('filter-path').value).toBe('/media/Movies');
        combo.destroy();
        document.body.innerHTML = '';
    });
});

describe('selectColumnPreset() manual column widths', () => {
    it('clears manual widths when switching to a different preset', () => {
        window.appState.currentColumnPresetId = '1';
        window.appState.temporaryColumnWidths = { 'file.filename': '924px' };

        selectColumnPreset('10');

        expect(window.appState.temporaryColumnWidths).toEqual({});
    });

    it('keeps manual widths when re-selecting the current preset', () => {
        window.appState.currentColumnPresetId = '1';
        window.appState.temporaryColumnWidths = { 'file.filename': '924px' };

        selectColumnPreset('1');

        expect(window.appState.temporaryColumnWidths).toEqual({ 'file.filename': '924px' });
    });
});

describe("the tab's unsaved change to a column preset", () => {
    const SAVED = [{key: 'file.filename', enabled: true}, {key: 'file.file_size', enabled: true}];
    const settle = () => new Promise((resolve) => { setTimeout(resolve, 80); });

    function hold() {
        document.body.innerHTML = '<input id="column-preset-id" value="5"><div id="column-preset-combo"></div>';
        window.appState.columnPresets = [{id: '5', name: 'Codec Audit', columns: SAVED}, {id: '6', name: 'Wide', columns: SAVED}];
        window.appState.currentColumnPresetId = '5';
        createComboBox({container: document.getElementById('column-preset-combo'), options: [], selectedValue: '', registryId: 'column-preset-combo', className: 'combobox--flat'});
        setTabColumns(withHighlightToggled(tabColumns(), 'file.filename'));
        renderColumnPresetSelect();
    }

    afterEach(() => {
        getCombobox('column-preset-combo')?.destroy();
        clearColumnDraft();
        document.body.innerHTML = '';
    });

    it('marks the control and its preset in the list, and nothing once it ends', () => {
        hold();
        const wrapper = getCombobox('column-preset-combo').getElement();
        expect(wrapper.querySelector('.combobox-mark').textContent).toBe('Modified');
        expect(getCombobox('column-preset-combo').getOptions().map((option) => [option.value, option.badge]))
            .toEqual([['__none__', undefined], ['5', 'Modified'], ['6', undefined]]);
        clearColumnDraft();
        renderColumnPresetSelect();
        expect(wrapper.querySelector('.combobox-mark').hidden).toBe(true);
    });

    it("shows each preset's description under its name in the toolbar's menu", () => {
        hold();
        window.appState.columnPresets = [{id: '5', name: 'Codec Audit', description: 'Shows the codecs.', columns: SAVED}, {id: '6', name: 'Wide', columns: SAVED}];
        renderColumnPresetSelect();
        expect(getCombobox('column-preset-combo').getOptions().map((option) => [option.value, option.description]))
            .toEqual([['__none__', undefined], ['5', 'Shows the codecs.'], ['6', undefined]]);
    });

    it('lists Built-In Columns beside a preset a person gave the same name, and each keeps its own choice', async () => {
        hold();
        clearColumnDraft();
        window.appState.columnPresets = [{id: '7', name: 'Built-In Columns', columns: SAVED}];
        window.appState.currentColumnPresetId = '__none__';
        document.getElementById('column-preset-id').value = '__none__';
        renderColumnPresetSelect();
        const combo = getCombobox('column-preset-combo');
        expect(combo.getOptions().map((option) => [option.value, option.label]))
            .toEqual([['__none__', 'Built-In Columns'], ['7', 'Built-In Columns']]);
        await selectColumnPreset('7');
        expect(document.getElementById('column-preset-id').value).toBe('7');
        await selectColumnPreset('__none__');
        expect(document.getElementById('column-preset-id').value).toBe('__none__');
    });

    it('names Built-In Columns when a person leaves its changed columns', async () => {
        const bootstrap = window.mediaUiBootstrap;
        window.mediaUiBootstrap = {...bootstrap, builtInColumns: {__none__: SAVED}};
        hold();
        clearColumnDraft();
        window.appState.currentColumnPresetId = '__none__';
        document.getElementById('column-preset-id').value = '__none__';
        setTabColumns(withHighlightToggled(tabColumns(), 'file.filename'));
        const switching = selectColumnPreset('6');
        await settle();
        expect(document.querySelector('.confirm-dialog__message').textContent)
            .toBe("Switching presets discards this tab's column changes to Built-In Columns.");
        document.querySelector('.confirm-dialog__ok').click();
        await switching;
        window.mediaUiBootstrap = bootstrap;
    });

    it('is asked about before another preset is shown, and kept on Cancel', async () => {
        hold();
        const combo = getCombobox('column-preset-combo');
        combo.setValue('6', true);
        const switching = selectColumnPreset('6');
        await settle();
        expect(document.querySelector('.confirm-dialog__message').textContent)
            .toBe("Switching presets discards this tab's column changes to Codec Audit.");
        [...document.querySelectorAll('.confirm-dialog button')].find((button) => button.textContent.trim() === 'Cancel').click();
        await switching;
        expect(combo.getValue()).toBe('5');
        expect(columnDraftHeld('5')).toBe(true);
        expect(document.getElementById('column-preset-id').value).toBe('5');
    });

    it('ends on Discard', async () => {
        hold();
        const switching = selectColumnPreset('6');
        await settle();
        document.querySelector('.confirm-dialog__ok').click();
        await switching;
        expect(columnDraftHeld('5')).toBe(false);
        expect(document.getElementById('column-preset-id').value).toBe('6');
    });
});

describe('isColumnBuilderOpen()', () => {
    it('returns false when view is default', () => {
        window.appState.columnBuilderView = 'default';
        expect(isColumnBuilderOpen()).toBe(false);
    });

    it('returns true when view is not default and modal is visible', () => {
        window.appState.columnBuilderView = 'templates';
        const modal = document.createElement('dialog');
        modal.id = 'column-builder-modal';
        modal.hidden = false;
        document.body.appendChild(modal);

        expect(isColumnBuilderOpen()).toBe(true);

        document.body.removeChild(modal);
    });
});

describe('closePresetDropdown()', () => {
    it('calls close on the registered combobox without throwing', () => {
        // closePresetDropdown calls getCombobox(type + '-preset-combo').close()
        // If no combobox is registered, it's a no-op.
        expect(() => closePresetDropdown('column')).not.toThrow();
    });
});

describe('renderFilterPresetSelect()', () => {
    it('preserves the preset loaded in the builder when the toolbar selection refreshes', () => {
        document.body.innerHTML = `
            <input id="preset-id" value="7">
            <input id="filter-builder-preset-id" value="6">
            <div id="filter-preset-combo"></div>
            <div id="filter-builder-preset-combo"></div>
        `;
        const toolbarCombo = createComboBox({
            container: document.getElementById('filter-preset-combo'),
            options: [{value: '7', label: 'Toolbar preset'}],
            selectedValue: '7',
            registryId: 'filter-preset-combo',
        });
        const builderCombo = createComboBox({
            container: document.getElementById('filter-builder-preset-combo'),
            options: [{value: '6', label: 'Builder preset'}],
            selectedValue: '6',
            registryId: 'filter-builder-preset-combo',
        });
        window.appState.filterPresets = [
            {id: '6', name: 'Builder preset'},
            {id: '7', name: 'Toolbar preset'},
        ];
        window.appState.currentFilterPresetId = '7';

        renderFilterPresetSelect();

        expect(builderCombo.getValue()).toBe('6');
        builderCombo.open();
        const option = document.querySelector('#filter-builder-preset-combo .combobox-option[data-value="6"]');
        toolbarCombo.open();
        const toolbarOption = document.querySelector('#filter-preset-combo .combobox-option[data-value="7"]');
        renderFilterPresetSelect();
        expect(option.isConnected).toBe(true);
        expect(toolbarOption.isConnected).toBe(true);
        toolbarCombo.destroy();
        builderCombo.destroy();
        document.body.innerHTML = '';
    });
});

describe('filter button sources', () => {
    const controls = [
        {key: 'q', domId: 'filter-q'},
        {key: 'temp_filters', domId: 'filter-temp-filters'},
        {key: 'task_results', domId: 'task-result-job-id'},
        {key: 'work_folder', domId: 'filter-work-folder-id'},
    ];

    async function toolbar(values = {}, presetId = '__none__') {
        vi.resetModules();
        window.mediaUiBootstrap.controlRegistry = controls.map((control) => ({
            ...control, queryParam: control.key, settingKey: null, scope: 'ephemeral', gate: null,
            multiValue: false, inShareableUrl: true, default: '',
        }));
        document.body.innerHTML = '<input id="preset-id"><div id="filter-preset-combo"></div>'
            + controls.map((control) => `<input id="${control.domId}">`).join('');
        document.getElementById('preset-id').value = presetId;
        controls.forEach((control) => {document.getElementById(control.domId).value = values[control.key] || '';});
        const {createComboBox: create} = await import('app/combobox');
        const {renderFilterPresetSelect: render} = await import('app/presets');
        const combo = create({
            container: document.getElementById('filter-preset-combo'),
            options: [], selectedValue: presetId, registryId: 'filter-preset-combo', title: 'Filters',
        });
        window.appState.filterPresets = [{id: '7', name: 'Hide extras'}];
        window.appState.conditionLabels = [{group: 'video', label: 'Video', fields: [{field: 'format', label: 'Format'}]}];
        render();
        const input = document.querySelector('#filter-preset-combo .combobox-input');
        const wrapper = combo.getElement();
        const summary = wrapper.querySelector('.combobox-summary');
        return {combo, input, wrapper, summary, render, cleanup() {
            combo.destroy(); window.mediaUiBootstrap.controlRegistry = []; document.body.innerHTML = '';
        }};
    }

    it('shows Show All on the button and No Preset in the menu with no sources', async () => {
        const t = await toolbar();
        expect(t.input.value).toBe('Show All');
        expect(t.wrapper.classList.contains('combobox--muted-label')).toBe(false);
        expect(t.combo.getOptions()[0].label).toBe('No Preset');
        expect(t.input.title).toBe('Show All');
        t.cleanup();
    });

    /**
     * The page draws the menu first, from partials/filter-preset-select.php, and the first live
     * update draws it again here, so the first option keeps the page's label and its case.
     */
    it('names the first option as the page draws it', async () => {
        const partial = readFileSync(path.resolve(import.meta.dirname, '../../src/Web/Views/partials/filter-preset-select.php'), 'utf8');
        const pageLabel = partial.match(/'value'\s*=>\s*'__none__',\s*'label'\s*=>\s*'([^']+)'/)?.[1];
        expect(pageLabel).toBe('No Preset');
        const t = await toolbar({}, '7');
        t.render();
        expect(t.combo.getOptions()[0].label).toBe(pageLabel);
        t.cleanup();
    });

    it('shows the preset alone in normal text', async () => {
        const t = await toolbar({}, '7');
        expect(t.input.value).toBe('Hide extras');
        expect(t.summary.hidden).toBe(true);
        expect(t.wrapper.classList.contains('combobox--muted-label')).toBe(false);
        expect(t.input.title).toBe('Filter preset: Hide extras');
        t.cleanup();
    });

    it.each([
        ['q', 'Search', 'kingdom', 'Search: kingdom'],
        ['temp_filters', 'Temporary Filters', '[{"source":"video","field":"format","operator":"eq","values":["AV1"]}]', 'Temporary Filters: Video Format: AV1'],
        ['task_results', 'Task Results', '12', 'Task Results: Job #12'],
        ['work_folder', 'Work Folder', '3', 'Work Folder: Folder #3'],
    ])('names %s in muted text without a preset', async (key, label, value, tooltip) => {
        const t = await toolbar({[key]: value});
        expect(t.input.value).toBe(label);
        expect(t.summary.hidden).toBe(true);
        expect(t.wrapper.classList.contains('combobox--muted-label')).toBe(true);
        expect(t.input.title).toBe(tooltip);
        expect(t.combo.getValue()).toBe('__none__');
        expect(t.combo.getOptions()[0].label).toBe('No Preset');
        t.cleanup();
    });

    /**
     * The page names each source from partials/filter-preset-select.php, and every live update
     * names it again here, so the button keeps the page's words and their case.
     */
    it('names each source as the page draws it', async () => {
        const partial = readFileSync(path.resolve(import.meta.dirname, '../../src/Web/Views/partials/filter-preset-select.php'), 'utf8');
        const list = partial.match(/foreach \(\[('q' => [^\]]+)\] as \$key => \$label\)/)?.[1] ?? '';
        const pageLabels = [...list.matchAll(/=>\s*'([^']+)'/g)].map((match) => match[1]);
        expect(pageLabels).toEqual(['Search', 'Temporary Filters', 'Task Results', 'Work Folder']);
        const t = await toolbar({q: 'kingdom', temp_filters: '[{"source":"video","field":"format","operator":"eq","values":["AV1"]}]', task_results: '12', work_folder: '3'}, '7');
        t.render();
        expect(t.summary.textContent).toBe(pageLabels.join(', '));
        t.cleanup();
    });

    it('keeps the preset first and lists two sources and their values', async () => {
        const t = await toolbar({q: 'kingdom', task_results: '12'}, '7');
        document.getElementById('task-result-job-id').dataset.taskLabel = 'Find Mixed Resolution';
        t.render();
        expect(t.input.value).toBe('Hide extras');
        expect(t.summary.textContent).toBe('Search, Task Results');
        expect(t.summary.hidden).toBe(false);
        expect(t.input.title).toBe('Filter preset: Hide extras\nSearch: kingdom\nTask Results: Find Mixed Resolution #12');
        expect(t.input.getAttribute('aria-label')).toBe('Filters: Hide extras, Search, Task Results');
        t.cleanup();
    });

    it('updates sources and tooltips without rebuilding an unchanged menu', async () => {
        const t = await toolbar({q: 'first'});
        t.combo.open();
        const option = t.wrapper.querySelector('[data-value="7"]');
        document.getElementById('filter-q').value = 'second';
        document.getElementById('task-result-job-id').value = '12';
        t.render();
        expect(t.input.value).toBe('Search, Task Results');
        expect(t.input.title).toBe('Search: second\nTask Results: Job #12');
        expect(option.isConnected).toBe(true);
        document.getElementById('filter-q').value = '';
        document.getElementById('task-result-job-id').value = '';
        t.render();
        expect(t.input.value).toBe('Show All');
        expect(t.input.title).toBe('Show All');
        expect(t.wrapper.classList.contains('combobox--muted-label')).toBe(false);
        t.cleanup();
    });

    it('lists all four sources and resolves the work folder name', async () => {
        const t = await toolbar({q: 'kingdom', temp_filters: '[{"source":"video","field":"format","operator":"eq","values":["AV1"]}]', task_results: '12', work_folder: '3'});
        document.body.insertAdjacentHTML('beforeend', '<span class="toolbar-scope-chip-label">Work folder: Review</span>');
        t.render();
        expect(t.input.value).toBe('Search, Temporary Filters, Task Results, Work Folder');
        expect(t.input.title).toBe('Search: kingdom\nTemporary Filters: Video Format: AV1\nTask Results: Job #12\nWork Folder: Review');
        t.cleanup();
    });

    it('leaves path and library out of the button', async () => {
        const t = await toolbar({task_results: '0', work_folder: '0'});
        document.body.insertAdjacentHTML('beforeend', '<input id="filter-path" value="/TV"><input id="filter-library-ids" value="4">');
        t.render();
        expect(t.input.value).toBe('Show All');
        t.cleanup();
    });
});

describe('renderColumnPresetSelect()', () => {
    it('keeps an unchanged builder menu intact during a toolbar refresh', () => {
        document.body.innerHTML = `
            <input id="column-preset-id" value="6">
            <input id="column-builder-preset-id" value="6">
            <div id="column-builder-preset-combo"></div>
        `;
        const builderCombo = createComboBox({
            container: document.getElementById('column-builder-preset-combo'),
            options: [{value: '6', label: 'Builder preset'}],
            selectedValue: '6',
            registryId: 'column-builder-preset-combo',
        });
        window.appState.columnPresets = [{id: '6', name: 'Builder preset'}];
        window.appState.currentColumnPresetId = '6';
        window.appState.columnBuilderMode = 'edit';

        renderColumnPresetSelect();
        builderCombo.open();
        const option = document.querySelector('#column-builder-preset-combo .combobox-option[data-value="6"]');
        renderColumnPresetSelect();
        expect(option.isConnected).toBe(true);
        builderCombo.destroy();
        document.body.innerHTML = '';
    });
});

describe('hasActiveAggregateComparison()', () => {
    it('detects a calculated operand from temporary rules', () => {
        document.body.innerHTML = `
            <input id="preset-id" value="__none__">
            <input id="filter-temp-filters">
        `;
        window.appState.filterPresets = [];
        document.getElementById('filter-temp-filters').value = JSON.stringify([{
            source: 'general', field: 'file_size', operator: 'percent_below_gte', enabled: true,
            compare_to: {source: 'calc_volume', field: 'avg_file_size'},
        }]);

        expect(hasActiveAggregateComparison()).toBe(true);
        document.body.innerHTML = '';
    });

    it('rejects scalar comparisons and disabled aggregate comparisons', () => {
        document.body.innerHTML = `
            <input id="preset-id" value="active">
            <input id="filter-temp-filters" value="">
        `;
        window.appState.filterPresets = [{id: 'active', rules: [
            {source: 'file', field: 'file_size', operator: 'gt', compare_to: {source: 'general', field: 'file_size'}},
            {source: 'file', field: 'file_size', operator: 'gt', enabled: false, compare_to: {source: 'calc_volume', field: 'avg_file_size'}},
        ]}];

        expect(hasActiveAggregateComparison()).toBe(false);
        document.body.innerHTML = '';
    });

    it('detects a calculated operand in the active preset', () => {
        document.body.innerHTML = `
            <input id="preset-id" value="active">
            <input id="filter-temp-filters" value="">
        `;
        window.appState.filterPresets = [{id: 'active', rules: [
            {source: 'general', field: 'file_size', operator: 'percent_below_gte', compare_to: {source: 'calc_volume', field: 'avg_file_size'}},
        ]}];

        expect(hasActiveAggregateComparison()).toBe(true);
        document.body.innerHTML = '';
    });
});

// dom.js spot checks

describe('dom registry', () => {
    it('dom.tableWrapper returns element when it exists', async () => {
        const { dom } = await import('app/dom');

        const wrapper = document.createElement('div');
        wrapper.id = 'media-table-wrapper';
        document.body.appendChild(wrapper);

        expect(dom.tableWrapper()).toBe(wrapper);

        document.body.removeChild(wrapper);
    });

    it('dom.tableWrapper returns null when element is missing', async () => {
        const { dom } = await import('app/dom');
        expect(dom.tableWrapper()).toBeNull();
    });

    it('dom.controlEl returns null for unknown key', async () => {
        const { dom } = await import('app/dom');
        expect(dom.controlEl('nonexistent-key')).toBeNull();
    });
});
