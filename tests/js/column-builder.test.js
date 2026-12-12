/**
 * Tests for column-builder.js. Pure utility functions.
 *
 * Mirrors: web/assets/js/app/column-builder.js
 */

import { describe, it, expect, beforeEach, vi, afterEach } from 'vitest';
import {
    normalizeColumnKey,
    splitColumnKey,
    normalizeWidthInput,
    widthPresetForValue,
    displayWidthInput,
    buildBuilderColumnKey,
    normalizeBuilderColumn,
    formatOptionsForColumn,
    getDefaultLabel,
    createBlankBuilderColumn,
    renderColumnBuilderRows,
    duplicateColumnBuilderRow,
    saveColumnPreset,
    duplicateSelectedColumnPreset,
    openColumnExport,
    isLayoutOnlyChange,
    columnPresetSort,
    cycleColumnBuilderSort,
    applyColumnPresetSort,
    columnBuilderHasUnsavedEdit,
    closeColumnBuilder,
    mutateColumnBuilder,
    openColumnBuilder,
    openColumnBuilderFromSelect,
    revertColumnPreset,
    saveColumnPresetAsNew,
    syncColumnBuilderRowsToState,
    syncColumnRevertEntry,
} from 'app/column-builder';
import { clearColumnDraft, columnDraftHeld, setTabColumns, tabColumns, withHighlightToggled } from 'app/column-draft';
import {closeColumnPicker} from 'app/column-picker';
import {getComboboxFromElement} from 'app/combobox';
import { appState } from 'app/state';
import {toast} from 'app/toast';
import { SIMPLE_COLUMN_PRESET_ID } from 'app/core';

// normalizeColumnKey

describe('normalizeColumnKey()', () => {
    it('returns empty string for empty input', () => {
        expect(normalizeColumnKey('')).toBe('');
    });

    it('returns empty string for whitespace', () => {
        expect(normalizeColumnKey('   ')).toBe('');
    });

    it('passes through unknown keys unchanged', () => {
        expect(normalizeColumnKey('file.filename')).toBe('file.filename');
        expect(normalizeColumnKey('video.codec_id')).toBe('video.codec_id');
    });








});

// splitColumnKey

describe('splitColumnKey()', () => {
    it('returns empty group/column/key for empty input', () => {
        const result = splitColumnKey('');
        expect(result).toEqual({ group: '', column: '', key: '' });
    });

    it('splits "file.filename" into group=file, column=filename', () => {
        const result = splitColumnKey('file.filename');
        expect(result.group).toBe('file');
        expect(result.column).toBe('filename');
        expect(result.key).toBe('file.filename');
    });

    it('handles source-only keys like "file."', () => {
        const result = splitColumnKey('file.');
        expect(result.group).toBe('file');
        expect(result.column).toBe('');
        expect(result.key).toBe('file.');
    });

    it('returns empty group/column for keys without dot', () => {
        const result = splitColumnKey('justkey');
        expect(result.group).toBe('');
        expect(result.column).toBe('');
        expect(result.key).toBe('justkey');
    });

    it('leaves a retired key as it is', () => {
        const result = splitColumnKey('mi.duration');
        expect(result.group).toBe('mi');
        expect(result.column).toBe('duration');
    });
});

// normalizeWidthInput

describe('normalizeWidthInput()', () => {
    it('returns "auto" for empty string', () => {
        expect(normalizeWidthInput('')).toBe('auto');
    });

    it('returns "auto" for "auto"', () => {
        expect(normalizeWidthInput('auto')).toBe('auto');
    });

    it('returns "max-content" for "max-content"', () => {
        expect(normalizeWidthInput('max-content')).toBe('max-content');
    });

    it('reads an option label as that option', () => {
        expect(normalizeWidthInput('Fit Content')).toBe('max-content');
        expect(normalizeWidthInput('160 px')).toBe('160px');
        expect(normalizeWidthInput('AUTO')).toBe('auto');
    });

    it('preserves explicit px values', () => {
        // Regression: the source regex used to be /^\d+(\.\d+)?px$/ (a
        // double-escaped \d that matches a literal backslash, never a digit),
        // so every custom px width was silently discarded to "auto".
        expect(normalizeWidthInput('120px')).toBe('120px');
        expect(normalizeWidthInput('45.5px')).toBe('45.5px');
        expect(normalizeWidthInput('120PX')).toBe('120px');
    });

    it('appends "px" to a bare number', () => {
        // Same regression source: bare numbers fell through to "auto" instead
        // of being treated as a pixel width.
        expect(normalizeWidthInput('200')).toBe('200px');
        expect(normalizeWidthInput('45.5')).toBe('45.5px');
    });

    it('reads a retired width name as "auto"', () => {
        for (const name of ['tiny', 'small', 'medium', 'large', 'extra-large', 'extra large', 'xlarge', 'xl', 'fit-content']) {
            expect(normalizeWidthInput(name)).toBe('auto');
        }
    });

    it('falls back to "auto" for unrecognized values', () => {
        expect(normalizeWidthInput('gibberish')).toBe('auto');
        expect(normalizeWidthInput('custom')).toBe('auto');
    });
});

// widthPresetForValue

describe('widthPresetForValue()', () => {
    it('returns "custom" for "__custom__" sentinel', () => {
        expect(widthPresetForValue('__custom__')).toBe('custom');
    });

    it('returns "auto" for "auto"', () => {
        expect(widthPresetForValue('auto')).toBe('auto');
    });

    it('returns the option for every fixed width and Fit Content', () => {
        for (const width of ['30px', '90px', '160px', '300px', '600px', 'max-content']) {
            expect(widthPresetForValue(width)).toBe(width);
        }
    });

    it('returns "custom" for a pixel width no option holds', () => {
        expect(widthPresetForValue('42px')).toBe('custom');
        expect(widthPresetForValue('100px')).toBe('custom');
    });
});

// displayWidthInput

describe('displayWidthInput()', () => {
    it('returns empty string for empty input', () => {
        expect(displayWidthInput('')).toBe('');
    });

    it('returns "Auto" for "auto"', () => {
        expect(displayWidthInput('auto')).toBe('Auto');
    });

    it('returns the option label for a fixed width', () => {
        expect(displayWidthInput('30px')).toBe('30 px');
        expect(displayWidthInput('600px')).toBe('600 px');
    });

    it('returns "Fit Content" for "max-content"', () => {
        expect(displayWidthInput('max-content')).toBe('Fit Content');
    });

    it('writes a custom pixel width as the list writes its widths, with a space before px', () => {
        // Regression: 250px used to normalize to "auto" (literal-backslash-d
        // regex), so a custom pixel width displayed as "Auto". It then showed "250px"
        // beside list widths such as "90 px", so one column list spelled widths two ways.
        expect(displayWidthInput('250px')).toBe('250 px');
        expect(displayWidthInput('80 px')).toBe('80 px');
        expect(displayWidthInput('12.5')).toBe('12.5 px');
    });
});

// buildBuilderColumnKey

describe('buildBuilderColumnKey()', () => {
    it('returns empty string when group is empty', () => {
        expect(buildBuilderColumnKey('', 'filename')).toBe('');
    });

    it('returns "file.filename" for group="file", column="filename"', () => {
        expect(buildBuilderColumnKey('file', 'filename')).toBe('file.filename');
    });

    it('returns "file." when column is empty (source-only selection)', () => {
        expect(buildBuilderColumnKey('file', '')).toBe('file.');
    });

    it('trims whitespace from inputs', () => {
        expect(buildBuilderColumnKey('  file  ', '  filename  ')).toBe('file.filename');
    });
});

// createBlankBuilderColumn

describe('createBlankBuilderColumn()', () => {
    it('returns a column with all expected keys', () => {
        const col = createBlankBuilderColumn();
        expect(col).toEqual({
            key: '',
            label: '',
            width: '',
            format: '',
            pinned: false,
            wrap: false,
            enabled: true,
            highlight: false,
            sort: '',
        });
    });

    it('returns a new object each call', () => {
        const a = createBlankBuilderColumn();
        const b = createBlankBuilderColumn();
        a.key = 'foo';
        expect(b.key).toBe('');
    });
});

// normalizeBuilderColumn / getDefaultLabel / formatOptionsForColumn

describe('normalizeBuilderColumn()', () => {
    it('normalizes a minimal column', () => {
        const result = normalizeBuilderColumn({ key: 'file.filename' });
        expect(result.key).toBe('file.filename');
        expect(result.width).toBe('auto');
        expect(result.format).toBe('auto');
        expect(result.pinned).toBe(false);
        expect(result.wrap).toBe(false);
        expect(result.enabled).toBe(true);
    });

    it('trims the whitespace around a key', () => {
        const result = normalizeBuilderColumn({ key: '  file.filename  ' });
        expect(result.key).toBe('file.filename');
    });

    it('preserves pinned flag', () => {
        const result = normalizeBuilderColumn({ key: 'file.filename', pinned: true });
        expect(result.pinned).toBe(true);
    });

    it('preserves wrap flag', () => {
        const result = normalizeBuilderColumn({ key: 'file.filename', wrap: true });
        expect(result.wrap).toBe(true);
    });

    it('treats missing enabled as true', () => {
        const result = normalizeBuilderColumn({ key: 'file.filename' });
        expect(result.enabled).toBe(true);
    });

    it('treats enabled: false as false', () => {
        const result = normalizeBuilderColumn({ key: 'file.filename', enabled: false });
        expect(result.enabled).toBe(false);
    });

    it('normalizes width through normalizeWidthInput', () => {
        const result = normalizeBuilderColumn({ key: 'file.filename', width: '160' });
        expect(result.width).toBe('160px');
    });

    it('falls back to "auto" format for unknown keys', () => {
        const result = normalizeBuilderColumn({ key: 'file.filename' });
        expect(result.format).toBe('auto');
    });

    it('keeps a sort direction and drops anything else', () => {
        expect(normalizeBuilderColumn({ key: 'file.filename', sort: 'DESC' }).sort).toBe('desc');
        expect(normalizeBuilderColumn({ key: 'file.filename', sort: 'sideways' }).sort).toBe('');
        expect(normalizeBuilderColumn({ key: 'file.filename' }).sort).toBe('');
    });
});

describe('formatOptionsForColumn()', () => {
    it('returns {auto: "Auto"} for unknown columns', () => {
        // Default when no columnMetadata matches
        expect(formatOptionsForColumn('nonexistent.key')).toEqual({ auto: 'Auto' });
    });
});

describe('getDefaultLabel()', () => {
    it('adapts saved default labels and preserves custom names', () => {
        appState.columnMetadata = [{
            key: 'entry.volume_plus_entry',
            label: 'Season + Episode',
            default_labels: ['Season / Disc + Episode / Track', 'Season + Episode'],
        }];
        expect(normalizeBuilderColumn({ key: 'entry.volume_plus_entry', label: 'Season / Disc + Episode / Track' }).label).toBe('Season + Episode');
        expect(normalizeBuilderColumn({ key: 'entry.volume_plus_entry', label: 'My Season / Disc' }).label).toBe('My Season / Disc');
        appState.columnMetadata[0].label = 'Season / Disc + Episode / Track';
        expect(normalizeBuilderColumn({ key: 'entry.volume_plus_entry', label: 'Season + Episode' }).label).toBe('Season / Disc + Episode / Track');
        appState.columnMetadata = [];
    });
    it('returns "Column" when no metadata and no column part', () => {
        // No metadata for this key, and no dot → column part is empty
        expect(getDefaultLabel('')).toBe('Column');
    });

    it('returns the column part from splitColumnKey when no metadata', () => {
        // No metadata, but split gives column part "filename"
        expect(getDefaultLabel('file.filename')).toBe('filename');
    });
});

// saveColumnPreset() auto-select regression
//
// Regression guard: renderColumnPresetSelect() (presets.js) reads the
// #column-preset-id hidden input BEFORE falling back to
// appState.currentColumnPresetId. saveColumnPreset() must write that
// hidden input itself, or the dropdown reverts to whatever preset was
// selected before the save.

describe('saveColumnPreset() auto-selects the saved preset', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <input id="column-builder-name" value="My Preset" />
            <input id="column-builder-preset-id" value="" />
            <input id="column-preset-id" value="1" />
        `;
        appState.columnBuilderColumns = [];
        appState.currentColumnPresetId = '1';
        appState.columnPresets = [{ id: '1', name: 'Old' }, { id: '48', name: 'My Preset' }];

        global.fetch = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            headers: { get: () => 'application/json' },
            json: () => Promise.resolve({
                ok: true,
                data: {
                    saved_preset_id: '48',
                    presets: [{ id: '1', name: 'Old' }, { id: '48', name: 'My Preset' }],
                },
            }),
        });
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('updates the #column-preset-id hidden input to the newly saved id', async () => {
        await saveColumnPreset();

        expect(document.getElementById('column-preset-id').value).toBe('48');
    });

    it('updates appState.currentColumnPresetId to the newly saved id', async () => {
        await saveColumnPreset();

        expect(appState.currentColumnPresetId).toBe('48');
    });

    it('applies the saved preset sort when the save switches presets', async () => {
        document.body.insertAdjacentHTML('beforeend', '<input id="filter-sort" value="title"><input id="filter-dir" value="asc">');
        appState.columnMetadata = [{ key: 'file.file_size', sort_key: 'size' }];
        appState.columnSortKeys = {'file.file_size': 'size'};
        global.fetch = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            headers: { get: () => 'application/json' },
            json: () => Promise.resolve({
                ok: true,
                data: {
                    saved_preset_id: '48',
                    presets: [{ id: '1', name: 'Old' }, { id: '48', name: 'My Preset', columns: [{ key: 'file.file_size', sort: 'desc' }] }],
                },
            }),
        });

        await saveColumnPreset();

        expect(document.getElementById('filter-sort').value).toBe('size');
        expect(document.getElementById('filter-dir').value).toBe('desc');
    });
});

describe("the builder with the tab's unsaved columns", () => {
    const SAVED = [
        { key: 'file.filename', label: 'Filename', pinned: true, enabled: true },
        { key: 'file.file_size', label: 'Size', enabled: true },
    ];
    const el = (id) => document.getElementById(id);
    const posted = () => Object.fromEntries(new URLSearchParams(String(global.fetch.mock.calls.at(-1)[1].body)));
    const settle = () => new Promise((resolve) => { setTimeout(resolve, 80); });
    const answer = async (selector) => {
        await settle();
        document.querySelector(selector).click();
        await settle();
    };

    beforeEach(() => {
        document.body.innerHTML = `
            <div id="column-builder-modal" data-builder="column" hidden><div id="column-builder-panel">
                <div class="modal-body"><div class="shared-builder-default-only"><div id="column-builder-rows"></div></div></div>
                <input id="column-builder-name"><input id="column-builder-preset-id">
                <button id="column-builder-revert" disabled></button><button id="column-builder-save-btn"></button>
            </div></div>
            <input id="column-preset-id" value="5"><input id="column-draft">
            <div id="media-table-wrapper"><table class="media-table"><thead><tr>
                <th data-column-key="file.filename"></th><th data-column-key="file.file_size"></th></tr></thead></table></div>`;
        appState.columnPresets = [{ id: '5', name: 'Codec Audit', columns: SAVED }];
        appState.currentColumnPresetId = '5';
        appState.columnBuilderGroups = [];
        appState.columnMetadata = [];
        // A group already fetched asks for no markers.
        appState.fieldPopulation = { 'file.filename': true };
        appState._fieldPopulationFetching = new Set();
        appState.columnBuilderDirty = false;
        window.mediaUiBootstrap = { builtInColumns: { [SIMPLE_COLUMN_PRESET_ID]: SAVED } };
        global.fetch = vi.fn((url, init) => Promise.resolve({
            ok: true, status: 200, headers: { get: () => 'application/json' },
            json: () => Promise.resolve(String(url).includes('column-catalog')
                ? { ok: true, data: { metadata: [], groups: [] } }
                : { ok: true, data: { saved_preset_id: new URLSearchParams(String(init?.body)).get('preset_id') || '9', presets: [...appState.columnPresets, { id: '9', name: 'New', columns: [] }] } }),
        }));
        clearColumnDraft();
        setTabColumns(withHighlightToggled(tabColumns(), 'file.file_size'));
    });

    afterEach(async () => {
        await closeColumnBuilder(true);
        clearColumnDraft();
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });

    it('opens with them as an edit to save, and closes without a question', async () => {
        await openColumnBuilder('5');
        expect(appState.columnBuilderColumns.map((column) => column.highlight)).toEqual([false, true]);
        expect(columnBuilderHasUnsavedEdit()).toBe(true);
        syncColumnRevertEntry();
        expect(el('column-builder-revert').disabled).toBe(false);
        expect(await closeColumnBuilder()).toBe(true);
        expect(document.querySelector('.confirm-dialog')).toBeNull();
        expect(columnDraftHeld()).toBe(true);
        expect(columnBuilderHasUnsavedEdit()).toBe(false);
    });

    it('saves them to the preset and ends the draft', async () => {
        await openColumnBuilder('5');
        await saveColumnPreset();
        expect(posted().preset_id).toBe('5');
        expect(JSON.parse(posted().columns_json).map((column) => column.highlight)).toEqual([undefined, true]);
        expect(columnDraftHeld()).toBe(false);
        expect(columnBuilderHasUnsavedEdit()).toBe(false);
    });

    it('saves them as a new preset under the name asked for', async () => {
        await openColumnBuilder('5');
        const saving = saveColumnPresetAsNew();
        await settle();
        const input = document.querySelector('.confirm-dialog input');
        expect(input.value).toBe('Codec Audit (1)');
        input.value = 'Codec Audit 2';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        await answer('.confirm-dialog__ok');
        await saving;
        expect(posted()).toMatchObject({ name: 'Codec Audit 2', preset_id: '' });
        expect(appState.currentColumnPresetId).toBe('9');
        expect(el('column-builder-preset-id').value).toBe('9');
        expect(el('column-builder-name').value).toBe('Codec Audit 2');
        expect(columnDraftHeld('5')).toBe(false);
    });

    it('puts the saved columns back on Revert Changes', async () => {
        await openColumnBuilder('5');
        const reverting = revertColumnPreset();
        await answer('.confirm-dialog__ok');
        await reverting;
        expect(columnDraftHeld()).toBe(false);
        expect(appState.columnBuilderColumns.map((column) => column.highlight)).toEqual([false, false]);
        syncColumnRevertEntry();
        expect(el('column-builder-revert').disabled).toBe(true);
    });

    it('opens changes to the built-in layout as a new preset', async () => {
        clearColumnDraft();
        appState.currentColumnPresetId = SIMPLE_COLUMN_PRESET_ID;
        el('column-preset-id').value = SIMPLE_COLUMN_PRESET_ID;
        setTabColumns(withHighlightToggled(tabColumns(), 'file.file_size'));
        openColumnBuilderFromSelect();
        await settle();
        expect(el('column-builder-preset-id').value).toBe('');
        expect(el('column-builder-name').value).toBe('My Columns');
        expect(appState.columnBuilderColumns.map((column) => column.highlight)).toEqual([false, true]);
        expect(await closeColumnBuilder()).toBe(true);
        expect(columnDraftHeld()).toBe(true);
    });

    it('highlights a row from its button', async () => {
        await openColumnBuilder('5');
        mutateColumnBuilder('toggle-highlight', 0);
        expect(appState.columnBuilderColumns[0].highlight).toBe(true);
        expect(appState.columnBuilderDirty).toBe(true);
        const button = document.querySelector('[data-action="toggle-highlight"]');
        expect(button.classList.contains('btn--active')).toBe(true);
        expect(button.dataset.tooltip).toBe('Remove highlight');
    });

    it('applies a save of highlights alone to the live header', async () => {
        clearColumnDraft();
        await openColumnBuilder('5');
        mutateColumnBuilder('toggle-highlight', 1);
        await saveColumnPreset();
        expect(document.querySelector('th[data-column-key="file.file_size"]').dataset.highlight).toBe('1');
        expect(document.querySelector('th[data-column-key="file.filename"]').dataset.highlight).toBeUndefined();
    });
});

// A row's controls

describe("a row's controls", () => {
    const rows = () => [...document.querySelectorAll('#column-builder-rows .column-builder-row')];
    const role = (index, name) => rows()[index].querySelector(`[data-role="${name}"]`);

    beforeEach(() => {
        document.body.innerHTML = '<div id="column-builder-rows"></div>';
        appState.columnBuilderGroups = [
            {key: 'file', label: 'File', options: [{key: 'filename', label: 'Filename', column_key: 'file.filename'}, {key: 'file_size', label: 'File Size', column_key: 'file.file_size'}]},
            {key: 'title', label: 'Title', options: [{key: 'year', label: 'Year', column_key: 'title.year'}]},
        ];
        appState.columnMetadata = [
            {key: 'file.filename', label: 'Filename', sort_key: 'filename'},
            {key: 'file.file_size', label: 'File Size', sort_key: 'size', format_options: {auto: 'Auto', bar: 'Bar'}},
            {key: 'title.year', label: 'Year'},
            {key: 'title.old', label: 'Old Column'},
        ];
        appState.fieldPopulation = {};
        appState._fieldPopulationFetching = new Set(['file', 'title']);
        appState.columnBuilderDirty = false;
        appState.columnBuilderColumns = [
            normalizeBuilderColumn({key: 'file.filename', pinned: true}),
            normalizeBuilderColumn({key: 'file.file_size', label: 'Bytes', width: '160px', sort: 'asc'}),
            normalizeBuilderColumn({key: 'title.old'}),
        ];
        renderColumnBuilderRows();
    });

    afterEach(closeColumnPicker);

    it('names the column in one cell, a column the server no longer offers too', () => {
        expect(rows().map((row) => row.querySelector('.columns-picker-trigger').textContent)).toEqual(['File › Filename', 'File › File Size', 'Title › Old Column']);
    });

    it('moves a row to another column and redraws that row alone', () => {
        const [first, , third] = rows();
        rows()[1].querySelector('[data-action="open-column"]').click();
        expect(document.querySelector('.columns-picker input[type="checkbox"]')).toBeNull();
        document.querySelector('[data-columns-source="title"]').click();
        document.querySelector('[data-columns-field="title.year"]').click();
        expect(appState.columnBuilderColumns[1]).toMatchObject({key: 'title.year', label: 'Year', format: 'auto', width: '160px'});
        expect(appState.columnBuilderDirty).toBe(true);
        expect(rows()[0]).toBe(first);
        expect(rows()[2]).toBe(third);
        expect(role(1, 'label').value).toBe('Year');
        expect(document.activeElement).toBe(rows()[1].querySelector('[data-action="open-column"]'));
    });

    it('keeps a row as it is when its own column is picked again', () => {
        rows()[1].querySelector('[data-action="open-column"]').click();
        document.querySelector('[data-columns-field="file.file_size"]').click();
        expect(appState.columnBuilderColumns[1].label).toBe('Bytes');
        expect(appState.columnBuilderDirty).toBe(false);
    });

    it('builds the format and width on their first use', () => {
        expect(document.querySelector('[data-combobox]')).toBeNull();
        expect(role(1, 'width-combo').querySelector('.combobox-input').value).toBe('160 px');
        role(1, 'format-combo').querySelector('.combobox-input').click();
        role(1, 'format-combo').querySelector('.combobox-option[data-value="bar"]').click();
        expect(appState.columnBuilderColumns[1].format).toBe('bar');
        expect(document.querySelectorAll('[data-combobox]')).toHaveLength(1);
    });

    it('shows every width one way, a width on the list and any other alike', () => {
        appState.columnBuilderColumns[0].width = '80px';
        renderColumnBuilderRows();
        expect([0, 1, 2].map((index) => role(index, 'width-combo').querySelector('.combobox-input').value)).toEqual(['80 px', '160 px', 'Auto']);

        role(0, 'width-combo').querySelector('.combobox-input').click();
        expect(role(0, 'width-combo').querySelector('.combobox-input').value).toBe('80 px');
        const input = role(0, 'width-combo').querySelector('.combobox-input');
        input.value = '120px';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        input.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
        expect(appState.columnBuilderColumns[0].width).toBe('120px');
        expect(role(0, 'width-combo').querySelector('.combobox-input').value).toBe('120 px');
    });

    it('reads a width typed and not yet committed, and leaves a width at rest alone', () => {
        role(1, 'width-combo').querySelector('.combobox-input').click();
        getComboboxFromElement(role(1, 'width-combo')).setValue('222px', true);
        syncColumnBuilderRowsToState();
        expect(appState.columnBuilderColumns.map((column) => column.width)).toEqual(['auto', '222px', 'auto']);
    });

    it('keeps the other rows through an add, a duplicate, and a removal', () => {
        const [first, second, third] = rows();
        second.querySelector('[data-action="duplicate"]').click();
        first.querySelector('[data-action="insert-after"]').click();
        expect(appState.columnBuilderColumns.map((column) => column.key)).toEqual(['file.filename', '', 'file.file_size', 'file.file_size', 'title.old']);
        expect([rows()[0], rows()[2], rows()[4]]).toEqual([first, second, third]);
        expect(rows().map((row) => row.querySelector('.shared-builder-row-num').textContent)).toEqual(['1', '2', '3', '4', '5']);
        expect(rows()[1].querySelector('.columns-picker-trigger').textContent).toBe('Choose Column');
        rows()[1].querySelector('[data-action="remove"]').click();
        expect(appState.columnBuilderColumns.map((column) => column.key)).toEqual(['file.filename', 'file.file_size', 'file.file_size', 'title.old']);
        third.querySelector('[data-action="toggle-highlight"]').click();
        expect(appState.columnBuilderColumns[3].highlight).toBe(true);
    });

    it('redraws each row a pin or a sort changes', () => {
        const pinned = () => rows().map((row) => row.classList.contains('is-pinned'));
        rows()[2].querySelector('[data-action="toggle-pin"]').click();
        expect(pinned()).toEqual([true, true, true]);
        rows()[1].querySelector('[data-action="toggle-pin"]').click();
        expect(pinned()).toEqual([true, false, false]);
        rows()[0].querySelector('[data-action="cycle-sort"]').click();
        const lit = () => rows().map((row) => row.querySelector('[data-action="cycle-sort"]').classList.contains('btn--active'));
        expect(lit()).toEqual([true, false, false]);
    });

    it('keeps each row with its column when a row is dragged', () => {
        const second = rows()[1];
        const transfer = {effectAllowed: '', dropEffect: '', setData() {}};
        const send = (type, target) => {
            const event = new Event(type, {bubbles: true, cancelable: true});
            Object.defineProperty(event, 'dataTransfer', {value: transfer});
            Object.defineProperty(event, 'clientY', {value: 30});
            target.dispatchEvent(event);
        };
        rows()[2].getBoundingClientRect = () => ({top: 0, height: 40});
        send('dragstart', second.querySelector('.shared-builder-drag-handle'));
        send('dragover', rows()[2]);
        send('drop', rows()[2]);
        expect(appState.columnBuilderColumns.map((column) => column.key)).toEqual(['file.filename', 'title.old', 'file.file_size']);
        expect(rows()[2]).toBe(second);
        expect(document.querySelector('.is-dragging, .is-drag-over-after')).toBeNull();
    });
});

// drag-and-drop: no active row drag

describe('renderColumnBuilderRows() drop with no active drag', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="column-builder-rows"></div>';
        appState.columnBuilderColumns = [
            normalizeBuilderColumn({ key: 'file.filename' }),
            normalizeBuilderColumn({ key: 'file.file_size' }),
            normalizeBuilderColumn({ key: 'file.file_mtime' }),
        ];
        appState.columnBuilderGroups = [];
        appState.columnMetadata = [];
        appState.fieldPopulation = {};
        appState._fieldPopulationFetching = new Set();
        appState.columnBuilderDragIndex = null;
        appState.columnBuilderDirty = false;
    });

    it('ignores a drop on a row when no builder drag is in progress (external drag)', () => {
        // Regression: Number(null) is 0, so with columnBuilderDragIndex still null
        // (nothing dragged from inside the builder. E.g. a file dragged in from
        // the desktop) a drop on a later row was treated as a drag of row 0 and
        // reordered the preset, marking it dirty.
        renderColumnBuilderRows();
        const before = appState.columnBuilderColumns.map((c) => c.key);

        const rows = document.querySelectorAll('#column-builder-rows .column-builder-row');
        expect(rows.length).toBe(3);
        rows[2].dispatchEvent(new Event('drop', { bubbles: true, cancelable: true }));

        expect(appState.columnBuilderColumns.map((c) => c.key)).toEqual(before);
        expect(appState.columnBuilderDirty).toBe(false);
    });

    it('ignores a drop on the empty container area when no builder drag is in progress', () => {
        // Same regression, container-level handler: the drop-on-empty-space branch
        // used to move row 0 to the end.
        renderColumnBuilderRows();
        const before = appState.columnBuilderColumns.map((c) => c.key);

        const container = document.getElementById('column-builder-rows');
        container.dispatchEvent(new Event('drop', { bubbles: false, cancelable: true }));

        expect(appState.columnBuilderColumns.map((c) => c.key)).toEqual(before);
        expect(appState.columnBuilderDirty).toBe(false);
    });
});

// drag-and-drop: handle-dragged reorder
//
// Positive coverage for the row-reorder drag itself. Only the drag handle is
// draggable="true" (so a drag can only originate there) and the handlers are
// delegated on the container, so this dispatches dragstart on the handle then
// dragover/drop on a target row. The sequence the previous per-row + arming
// model left untested, which is how the drag regressed unnoticed.

describe('renderColumnBuilderRows() handle drag reorder', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="column-builder-rows"></div>';
        appState.columnBuilderColumns = [
            normalizeBuilderColumn({ key: 'file.filename' }),
            normalizeBuilderColumn({ key: 'file.file_size' }),
            normalizeBuilderColumn({ key: 'file.file_mtime' }),
        ];
        appState.columnBuilderGroups = [];
        appState.columnBuilderMetadata = [];
        appState.columnMetadata = [];
        appState.fieldPopulation = {};
        appState._fieldPopulationFetching = new Set();
        appState.columnBuilderDragIndex = null;
        appState.columnBuilderDirty = false;
    });

    /** @param {string} type @param {{clientY?: number, dataTransfer?: unknown, target?: Element}} [opts] */
    function dragEvent(type, opts = {}) {
        const event = new Event(type, {bubbles: true, cancelable: true});
        Object.defineProperty(event, 'clientY', {value: opts.clientY ?? 0});
        Object.defineProperty(event, 'dataTransfer', {value: opts.dataTransfer ?? null});
        if (opts.target) {
            Object.defineProperty(event, 'target', {value: opts.target});
        }
        return event;
    }

    it('moves a row dragged by its handle onto a later row and clears the dragging state', () => {
        renderColumnBuilderRows();
        const rows = () => [...document.querySelectorAll('#column-builder-rows .column-builder-row')];
        expect(rows().length).toBe(3);
        const handle0 = /** @type {HTMLElement} */ (rows()[0].querySelector('.shared-builder-drag-handle'));

        // The drag handle is the draggable source, not the row.
        expect(handle0.getAttribute('draggable')).toBe('true');
        expect(rows()[0].getAttribute('draggable')).toBe(null);

        const transfer = {effectAllowed: '', dropEffect: '', setData() {}};
        handle0.dispatchEvent(dragEvent('dragstart', {dataTransfer: transfer, target: handle0}));
        expect(appState.columnBuilderDragIndex).toBe(0);
        expect(rows()[0].classList.contains('is-dragging')).toBe(true);

        // Drop onto the bottom half of row 2 → placement "after" → index 2.
        rows()[2].getBoundingClientRect = () => ({top: 0, left: 0, right: 100, bottom: 40, width: 100, height: 40});
        rows()[2].dispatchEvent(dragEvent('dragover', {clientY: 30, dataTransfer: transfer, target: rows()[2]}));
        rows()[2].dispatchEvent(dragEvent('drop', {clientY: 30, dataTransfer: transfer, target: rows()[2]}));

        expect(appState.columnBuilderColumns.map((c) => c.key)).toEqual([
            'file.file_size', 'file.file_mtime', 'file.filename',
        ]);
        expect(appState.columnBuilderDirty).toBe(true);
        // After the re-render no row carries the dragging class.
        expect(document.querySelector('#column-builder-rows .is-dragging')).toBeNull();
        expect(appState.columnBuilderDragIndex).toBe(null);
    });

    it('keeps the source row dimmed while the pointer crosses other rows', () => {
        // The dragover indicator sweep used to strip is-dragging from every row,
        // so the row you picked up stopped being dimmed the moment you moved
        // over another one. The only cue for what was being dragged.
        renderColumnBuilderRows();
        const rows = () => [...document.querySelectorAll('#column-builder-rows .column-builder-row')];
        const handle0 = /** @type {HTMLElement} */ (rows()[0].querySelector('.shared-builder-drag-handle'));
        const transfer = {effectAllowed: '', dropEffect: '', setData() {}};

        handle0.dispatchEvent(dragEvent('dragstart', {dataTransfer: transfer, target: handle0}));
        rows()[2].getBoundingClientRect = () => ({top: 0, left: 0, right: 100, bottom: 40, width: 100, height: 40});
        rows()[2].dispatchEvent(dragEvent('dragover', {clientY: 30, dataTransfer: transfer, target: rows()[2]}));

        expect(rows()[0].classList.contains('is-dragging')).toBe(true);
        expect(rows()[2].classList.contains('is-drag-over-after')).toBe(true);

        // Moving out over empty container space retargets the drop to the end,
        // so the row indicator must go with it rather than point somewhere else.
        const container = document.getElementById('column-builder-rows');
        container.dispatchEvent(dragEvent('dragover', {clientY: 300, dataTransfer: transfer, target: container}));
        expect(document.querySelector('#column-builder-rows .is-drag-over-after, #column-builder-rows .is-drag-over-before')).toBeNull();
        expect(rows()[0].classList.contains('is-dragging')).toBe(true);
    });

    it('moves the row to the end when dropped on a non-row child of the container', () => {
        // dragover advertises a valid "move" for anything that is not a row.
        // including a non-row child. drop used to require
        // event.target === container exactly, so it refused the drop the cursor
        // had just said was fine, and the row snapped back with no explanation.
        renderColumnBuilderRows();
        const rows = () => [...document.querySelectorAll('#column-builder-rows .column-builder-row')];
        const handle0 = /** @type {HTMLElement} */ (rows()[0].querySelector('.shared-builder-drag-handle'));
        const transfer = {effectAllowed: '', dropEffect: '', setData() {}};
        const container = document.getElementById('column-builder-rows');
        const filler = document.createElement('div');
        container.appendChild(filler);

        handle0.dispatchEvent(dragEvent('dragstart', {dataTransfer: transfer, target: handle0}));
        // dragover over the non-row child: allowed, and it clears row markers.
        filler.dispatchEvent(dragEvent('dragover', {dataTransfer: transfer, target: filler}));
        expect(transfer.dropEffect).toBe('move');
        filler.dispatchEvent(dragEvent('drop', {dataTransfer: transfer, target: filler}));

        expect(appState.columnBuilderColumns.map((c) => c.key)).toEqual([
            'file.file_size', 'file.file_mtime', 'file.filename',
        ]);
        expect(appState.columnBuilderDragIndex).toBe(null);
    });

    it('keeps the order when the drop is not on a row (no target element)', () => {
        renderColumnBuilderRows();
        const rows = () => [...document.querySelectorAll('#column-builder-rows .column-builder-row')];
        const before = appState.columnBuilderColumns.map((c) => c.key);
        const handle0 = /** @type {HTMLElement} */ (rows()[0].querySelector('.shared-builder-drag-handle'));
        const transfer = {effectAllowed: '', dropEffect: '', setData() {}};

        handle0.dispatchEvent(dragEvent('dragstart', {dataTransfer: transfer, target: handle0}));
        // dragend with no preceding drop on a row. E.g. the user let go off-modal.
        handle0.dispatchEvent(dragEvent('dragend', {target: handle0}));

        expect(appState.columnBuilderColumns.map((c) => c.key)).toEqual(before);
        expect(appState.columnBuilderDragIndex).toBe(null);
        expect(document.querySelector('#column-builder-rows .is-dragging')).toBeNull();
    });
});

// duplicateColumnBuilderRow
//
// Regression: "Duplicate row" used to blank the clone's key and label,
// producing an empty row indistinguishable from "Add row". The button
// read as "duplicate does nothing". A duplicate must copy the whole row,
// matching the filter and style builders' duplicate behavior.

describe('duplicateColumnBuilderRow()', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="column-builder-rows"></div>';
        appState.columnBuilderColumns = [
            normalizeBuilderColumn({ key: 'file.filename', label: 'Filename', width: '200px', format: 'auto', pinned: true }),
            normalizeBuilderColumn({ key: 'file.file_size', label: 'Size' }),
        ];
        appState.columnBuilderGroups = [];
        appState.columnMetadata = [];
        appState.fieldPopulation = {};
        appState._fieldPopulationFetching = new Set();
        appState.columnBuilderMode = 'edit';
        appState.columnPresets = [];
        appState.columnBuilderDirty = false;
    });

    it('inserts a full copy of the source row directly after it', () => {
        duplicateColumnBuilderRow(0);

        expect(appState.columnBuilderColumns.length).toBe(3);
        const clone = appState.columnBuilderColumns[1];
        const source = appState.columnBuilderColumns[0];
        // A true duplicate: key + label + width + format + pinned all copied.
        expect(clone.key).toBe('file.filename');
        expect(clone.label).toBe('Filename');
        expect(clone.width).toBe('200px');
        expect(clone.format).toBe(source.format);
        expect(clone.pinned).toBe(true);
        // And it is a distinct object, not an alias of the source.
        expect(clone).not.toBe(source);
        // The original second column is now pushed to index 2.
        expect(appState.columnBuilderColumns[2].key).toBe('file.file_size');
        expect(appState.columnBuilderDirty).toBe(true);
    });

    it('is a no-op for an out-of-range index', () => {
        duplicateColumnBuilderRow(99);
        expect(appState.columnBuilderColumns.length).toBe(2);
    });

    it('leaves the sort on the source row, because a preset sorts by one column', () => {
        appState.columnBuilderColumns[0].sort = 'asc';

        duplicateColumnBuilderRow(0);

        expect(appState.columnBuilderColumns[0].sort).toBe('asc');
        expect(appState.columnBuilderColumns[1].sort).toBe('');
    });
});

// Column preset sort

const SORT_METADATA = [
    { key: 'file.filename', sort_key: 'filename' },
    { key: 'file.file_size', sort_key: 'size' },
    { key: 'title.title_tags', sort_key: '' },
];

describe('columnPresetSort()', () => {
    it('resolves the sorting column to its sort key', () => {
        const columns = [{ key: 'file.filename' }, { key: 'file.file_size', sort: 'desc' }];
        expect(columnPresetSort(columns, Object.fromEntries(SORT_METADATA.map((entry) => [entry.key, entry.sort_key])))).toEqual({ sort: 'size', dir: 'desc' });
    });

    it('skips a hidden column and one with no sort key', () => {
        const columns = [
            { key: 'file.filename', sort: 'asc', enabled: false },
            { key: 'title.title_tags', sort: 'asc' },
        ];
        expect(columnPresetSort(columns, Object.fromEntries(SORT_METADATA.map((entry) => [entry.key, entry.sort_key])))).toBeNull();
    });

    it('answers null for a preset with no columns', () => {
        expect(columnPresetSort(undefined, Object.fromEntries(SORT_METADATA.map((entry) => [entry.key, entry.sort_key])))).toBeNull();
    });
});

describe('cycleColumnBuilderSort()', () => {
    beforeEach(() => {
        appState.columnMetadata = SORT_METADATA;
        appState.columnSortKeys = Object.fromEntries(SORT_METADATA.map((entry) => [entry.key, entry.sort_key]));
        appState.columnBuilderColumns = [
            normalizeBuilderColumn({ key: 'file.filename', sort: 'asc' }),
            normalizeBuilderColumn({ key: 'file.file_size' }),
            normalizeBuilderColumn({ key: 'title.title_tags' }),
        ];
    });

    it('steps none, ascending, descending and back to none', () => {
        const seen = [];
        for (let i = 0; i < 3; i++) {
            cycleColumnBuilderSort(1);
            seen.push(appState.columnBuilderColumns[1].sort);
        }
        expect(seen).toEqual(['asc', 'desc', '']);
    });

    it('clears every other row, so one column sorts', () => {
        cycleColumnBuilderSort(1);
        expect(appState.columnBuilderColumns.map((column) => column.sort)).toEqual(['', 'asc', '']);
    });

    it('does nothing on a column that cannot sort', () => {
        cycleColumnBuilderSort(2);
        expect(appState.columnBuilderColumns.map((column) => column.sort)).toEqual(['asc', '', '']);
    });
});

describe('applyColumnPresetSort()', () => {
    beforeEach(() => {
        document.body.innerHTML = '<input id="filter-sort" value="title"><input id="filter-dir" value="desc">';
        appState.columnMetadata = [];
        appState.columnSortKeys = Object.fromEntries(SORT_METADATA.map((entry) => [entry.key, entry.sort_key]));
        appState.defaultSort = { sort: 'filename', dir: 'asc' };
        appState.columnPresets = [
            { id: '5', columns: [{ key: 'file.file_size', sort: 'desc' }] },
            { id: '6', columns: [{ key: 'file.file_size' }] },
        ];
    });

    afterEach(() => {
        appState.defaultSort = null;
    });

    it('writes the preset sort into the fields the next fetch sends', () => {
        applyColumnPresetSort('5');
        expect(document.getElementById('filter-sort').value).toBe('size');
        expect(document.getElementById('filter-dir').value).toBe('desc');
    });

    it('falls back to the saved default for a preset with no sort', () => {
        applyColumnPresetSort('6');
        expect(document.getElementById('filter-sort').value).toBe('filename');
        expect(document.getElementById('filter-dir').value).toBe('asc');
    });

    it('falls back to the saved default for the built-in layout', () => {
        applyColumnPresetSort(SIMPLE_COLUMN_PRESET_ID);
        expect(document.getElementById('filter-sort').value).toBe('filename');
    });
});

// isLayoutOnlyChange

describe('isLayoutOnlyChange()', () => {
    // Each row is one case of the layout-only decision.
    const base = [
        {key: 'file.filename', label: 'Filename', format: 'auto', width: 'auto', pinned: false, wrap: false, enabled: true},
        {key: 'video.format', label: 'Format', format: 'auto', width: 'auto', pinned: false, wrap: false, enabled: true},
    ];

    /** @param {typeof base} cols */
    const clone = (cols) => cols.map((c) => ({...c}));

    it('a pin-only change is layout-only', () => {
        const after = clone(base);
        after[0].pinned = true;
        expect(isLayoutOnlyChange(base, after)).toBe(true);
    });

    it('a highlight-only change is layout-only', () => {
        const after = clone(base);
        after[1].highlight = true;
        expect(isLayoutOnlyChange(base, after)).toBe(true);
    });

    it('a width-only change is NOT layout-only (server resolves auto/default_width)', () => {
        // A width change is never layout-only, because the server maps
        // `auto` → per-column default_width and emits data-width-mode, which the
        // client cannot faithfully reproduce. So width changes always reload.
        const after = clone(base);
        after[1].width = '200px';
        expect(isLayoutOnlyChange(base, after)).toBe(false);
    });

    it('a pin change that also reorders columns is NOT layout-only', () => {
        // Reordering changes server-rendered <td> order.
        const after = [clone(base)[1], clone(base)[0]];
        expect(isLayoutOnlyChange(base, after)).toBe(false);
    });

    it('a label change is NOT layout-only', () => {
        const after = clone(base);
        after[0].label = 'Renamed';
        expect(isLayoutOnlyChange(base, after)).toBe(false);
    });

    it('a format change is NOT layout-only', () => {
        const after = clone(base);
        after[0].format = 'duration';
        expect(isLayoutOnlyChange(base, after)).toBe(false);
    });

    it('a wrap change is NOT layout-only', () => {
        const after = clone(base);
        after[0].wrap = true;
        expect(isLayoutOnlyChange(base, after)).toBe(false);
    });

    it('disabling a column is NOT layout-only', () => {
        const after = clone(base);
        after[0].enabled = false;
        expect(isLayoutOnlyChange(base, after)).toBe(false);
    });

    it('adding a column is NOT layout-only', () => {
        const after = clone(base);
        after.push({key: 'audio.codec', label: 'Codec', format: 'auto', width: 'auto', pinned: false, wrap: false, enabled: true});
        expect(isLayoutOnlyChange(base, after)).toBe(false);
    });

    it('removing a column is NOT layout-only', () => {
        const after = clone(base).slice(0, 1);
        expect(isLayoutOnlyChange(base, after)).toBe(false);
    });

    it('a sort change is NOT layout-only, because it reorders the rows', () => {
        const after = clone(base);
        after[1].sort = 'desc';
        expect(isLayoutOnlyChange(base, after)).toBe(false);
    });

    it('a no-op save (nothing changed) is layout-only', () => {
        expect(isLayoutOnlyChange(base, clone(base))).toBe(true);
    });

    it('undefined before (new preset) is NOT layout-only', () => {
        // A new preset has no comparable prior state. Must reload.
        expect(isLayoutOnlyChange(undefined, clone(base))).toBe(false);
    });

    it('mismatched length is NOT layout-only', () => {
        expect(isLayoutOnlyChange(base.slice(0, 1), clone(base))).toBe(false);
    });
});

describe('openColumnExport() request', () => {
    it('exports the selected preset using the bootstrap token before state is populated', async () => {
        const oldStateToken = appState.csrfToken;
        const oldBootstrapToken = window.mediaUiBootstrap.csrfToken;
        appState.csrfToken = '';
        window.mediaUiBootstrap.csrfToken = 'bootstrap-export-token';
        document.body.innerHTML = '<input id="column-builder-preset-id" value="48"><textarea id="column-builder-export-textarea"></textarea>';
        const exported = {name: 'My columns', columns: ['file.filename']};
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
            ok: true,
            headers: {get: () => 'application/json'},
            json: async () => ({ok: true, data: exported}),
        }));
        try {
            await openColumnExport();

            const [url, init] = fetch.mock.calls[0];
            expect(url).toBe('/ui/media/column-presets/export');
            expect(init.method).toBe('POST');
            expect(init.credentials).toBe('same-origin');
            expect(init.headers['HX-Request']).toBe('true');
            expect(init.headers['X-CSRF-Token']).toBe('bootstrap-export-token');
            expect(init.body.get('preset_id')).toBe('48');
            expect(init.body.get('_csrf')).toBe('bootstrap-export-token');
            expect(JSON.parse(document.getElementById('column-builder-export-textarea').value)).toEqual(exported);
        } finally {
            appState.csrfToken = oldStateToken;
            window.mediaUiBootstrap.csrfToken = oldBootstrapToken;
            document.body.innerHTML = '';
            vi.unstubAllGlobals();
        }
    });
});


describe('openColumnExport() on a new draft', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
        appState.currentColumnPresetId = '';
    });

    it('asks for a save instead of exporting the table preset', async () => {
        document.body.innerHTML = '<input id="column-builder-preset-id" value=""><textarea id="column-builder-export-textarea"></textarea>';
        appState.currentColumnPresetId = '12';
        const request = vi.fn();
        vi.stubGlobal('fetch', request);
        const warning = vi.spyOn(toast, 'warning');

        await openColumnExport();

        expect(request).not.toHaveBeenCalled();
        expect(warning).toHaveBeenCalledWith('Save the current preset before exporting.');
    });
});

describe('column preset save failures', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it.each([
        ['string', 'The preset could not be saved.'],
        ['structured', {code: 'save_failed', message: 'The preset could not be saved.', meta: {}}],
    ])('shows the server message in a toast for a %s error without an alert', async (_shape, error) => {
        document.body.innerHTML = `
            <div id="column-builder-modal">
                <input id="column-builder-name" value="My preset">
                <input id="column-builder-preset-id" value="7">
                <div id="column-builder-rows"></div>
            </div>
        `;
        appState.columnBuilderDirty = true;
        appState.columnBuilderColumns = [];
        const request = vi.fn().mockResolvedValue({
            ok: false, status: 400, headers: {get: () => 'application/json'},
            json: async () => ({ok: false, error}),
        });
        vi.stubGlobal('fetch', request);
        const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});
        const toastSpy = vi.spyOn(toast, 'error');

        await saveColumnPreset();

        expect(request).toHaveBeenCalledWith('/ui/media/column-presets/save', expect.any(Object));
        expect(toastSpy).toHaveBeenCalledWith('The preset could not be saved.');
        expect(document.body.textContent).toContain('The preset could not be saved.');
        expect(document.getElementById('column-builder-modal').hidden).toBe(false);
        expect(appState.columnBuilderDirty).toBe(true);
        expect(alertSpy).not.toHaveBeenCalled();
    });
});

describe('duplicateSelectedColumnPreset() builder identity', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
        appState.currentColumnPresetId = '';
    });

    it.each(['', '81'])('uses only the builder id "%s" while the table uses 12', async (builderId) => {
        document.body.innerHTML = '<input id="column-builder-preset-id">';
        document.getElementById('column-builder-preset-id').value = builderId;
        appState.currentColumnPresetId = '12';
        const request = vi.fn().mockResolvedValue({
            ok: false, status: 400, headers: {get: () => 'application/json'},
            text: async () => JSON.stringify({ok: false, error: 'Duplicate refused.'}),
        });
        vi.stubGlobal('fetch', request);
        const warning = vi.spyOn(toast, 'warning');
        vi.spyOn(toast, 'error');

        await duplicateSelectedColumnPreset();

        if (builderId === '') {
            expect(request).not.toHaveBeenCalled();
            expect(warning).toHaveBeenCalledWith('Save the current preset before duplicating.');
            return;
        }
        expect(request).toHaveBeenCalledTimes(1);
        const [url, init] = request.mock.calls[0];
        expect(url).toBe('/ui/media/column-presets/duplicate');
        expect(new URLSearchParams(init.body).get('preset_id')).toBe('81');
    });
});

describe('the shared preset response reader', () => {
    it.each([
        new Response('<html>Server error</html>', {status: 502}),
        new Response('log line before {"ok":true}', {status: 200}),
        new Response('{"ok":true}', {status: 500}),
    ])('settles a malformed or failed preset response', async response => {
        const {postForm} = await import('app/column-builder');
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response));
        try {
            expect(await postForm('/ui/media/column-presets/save', {name: 'Test'})).toEqual({ok: false, error: 'Tabularr’s server answered without saying what went wrong. Try again, and if it fails again, look on the Settings → Events page for the reason.'});
        } finally {
            vi.unstubAllGlobals();
        }
    });
});
