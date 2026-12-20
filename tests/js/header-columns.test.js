/** Tests changing the media table's columns from its header: menu, picker, and drag. */

import {beforeAll, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/builder-catalogs', () => ({loadColumnCatalog: vi.fn(() => Promise.resolve({ok: true}))}));
vi.mock('app/column-builder', () => ({openColumnBuilderFromSelect: vi.fn()}));
vi.mock('app/context-menus', () => ({
    ctxItem: (action, inner, cls = '', attrs = '') => `<div class="menu-item${cls}" data-action="${action}"${attrs}>${inner}</div>`,
    dismissContextMenu: vi.fn(() => document.querySelector('.ctx-menu')?.remove()),
    presentContextMenu: vi.fn((html) => {
        document.querySelector('.ctx-menu')?.remove();
        const menu = document.createElement('div');
        menu.className = 'ctx-menu';
        menu.innerHTML = html;
        document.body.appendChild(menu);
        return menu;
    }),
}));
vi.mock('app/field-population', () => ({decorateFieldOption: (option) => option, ensureGroupFieldPopulation: vi.fn()}));
vi.mock('app/grid-tree', () => ({keepTreeAcrossReload: vi.fn()}));
vi.mock('app/media-grid', () => ({getMediaGrid: vi.fn(() => null)}));
vi.mock('app/presets', () => ({fetchTable: vi.fn(), renderColumnPresetSelect: vi.fn()}));
vi.mock('app/table-layout', () => ({
    fitColumnToResidentRows: vi.fn(),
    keepTableScroll: vi.fn(),
    pinnedColumnsEnabled: vi.fn(() => true),
    redrawCanvasColumns: vi.fn(),
}));
vi.mock('app/table-options', () => ({openTableOptionsAt: vi.fn()}));

import {columnCategoryHeadingHtml} from 'app/builder-columns';
import {openColumnBuilderFromSelect} from 'app/column-builder';
import {clearColumnDraft, columnDraftHeld, tabColumns} from 'app/column-draft';
import {dismissContextMenu} from 'app/context-menus';
import {flashAddedColumn, matchPickerFields, pickerFields, redrawToggledHighlights} from 'app/header-columns';
import {keepTreeAcrossReload} from 'app/grid-tree';
import {runPageInit} from 'app/page-init';
import {fetchTable, renderColumnPresetSelect} from 'app/presets';
import {appState} from 'app/state';
import {fitColumnToResidentRows, keepTableScroll, redrawCanvasColumns} from 'app/table-layout';
import {openTableOptionsAt} from 'app/table-options';

const SAVED = [
    {key: 'file.filename', pinned: true, enabled: true},
    {key: 'title.title', pinned: false, enabled: true},
    {key: 'video.width', label: 'Resolution', pinned: false, enabled: false},
    {key: 'file.file_size', pinned: false, enabled: true},
];
const GROUPS = [
    {key: 'file', label: 'File', options: [{key: 'filename', label: 'Filename'}, {key: 'file_size', label: 'File Size'}]},
    {key: 'video', label: 'Video', options: [{key: 'width', label: 'Width'}]},
    {key: 'tmdb_title', label: 'TMDB Title', options: [{key: 'original_language', label: 'Original Language'}]},
    {key: 'audio', label: 'Audio', options: [{key: 'language', label: 'Language', column_key: 'audio.language'}]},
    {key: 'emby_file', label: 'Emby File', available: false, options: [{key: 'path', label: 'Path'}]},
];

const header = (key) => document.querySelector(`th[data-column-key="${key}"]`);
const shownKeys = () => tabColumns().filter((column) => column.enabled !== false).map((column) => column.key);
const flush = () => new Promise((resolve) => { setTimeout(resolve, 0); });

function openMenu(cell) {
    const event = new MouseEvent('contextmenu', {bubbles: true, cancelable: true, clientX: 30, clientY: 40});
    cell.dispatchEvent(event);
    return {menu: document.querySelector('.ctx-menu'), event};
}
const choose = (menu, action) => menu.querySelector(`[data-action="${action}"]`).click();

beforeAll(() => {
    document.body.dataset.page = 'media-table';
    runPageInit();
});

beforeEach(() => {
    const cell = (key, label, pinned = '') => `<th class="media-table-header-cell" data-column-key="${key}" data-column-label="${label}"${pinned}><span class="media-table-header-label">${label}</span><span class="media-table-resize-handle"></span></th>`;
    document.body.innerHTML = `
        <input type="hidden" id="column-draft"><input type="hidden" id="column-preset-id" value="5">
        <section id="media-table-wrapper"><div data-table-scroll><table class="media-table"><thead><tr>
            <th class="col-select" data-col-type="select"></th>
            ${cell('file.filename', 'Filename', ' data-pinned="1"')}${cell('title.title', 'Title')}${cell('task_result.match', 'Result')}${cell('file.file_size', 'File Size')}
        </tr></thead><tbody><tr><td id="body-cell">x</td></tr></tbody></table></div></section>`;
    [...document.querySelectorAll('th[data-column-key]')].forEach((th, index) => {
        th.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: index * 100, right: index * 100 + 100, width: 100, top: 0, bottom: 20, height: 20});
    });
    appState.columnPresets = [{id: '5', name: 'Codec Audit', columns: SAVED}];
    appState.currentColumnPresetId = '5';
    appState.columnBuilderGroups = GROUPS;
    appState.flashColumnKey = '';
    clearColumnDraft();
    vi.clearAllMocks();
});

describe('the header menu', () => {
    it('opens on a header and not on a row', () => {
        expect(openMenu(document.getElementById('body-cell')).menu).toBeNull();
        const {menu, event} = openMenu(header('title.title'));
        expect(event.defaultPrevented).toBe(true);
        expect(menu.querySelector('.menu-heading').textContent).toBe('Title');
        expect([...menu.querySelectorAll('.menu-item')].map((item) => item.textContent.trim())).toEqual([
            'Add Column…', 'Remove Column', 'Highlight Column', 'Fit Column to Content', 'Column Builder…', 'Table Options…',
        ]);
    });

    it('offers what needs no column on the checkbox header', () => {
        const {menu} = openMenu(document.querySelector('.col-select'));
        expect([...menu.querySelectorAll('.menu-item')].map((item) => item.dataset.action)).toEqual(['add', 'builder', 'options']);
    });

    it('offers no change to a column the preset does not hold', () => {
        const {menu} = openMenu(header('task_result.match'));
        expect([...menu.querySelectorAll('.menu-item')].map((item) => item.dataset.action)).toEqual(['add', 'fit', 'builder', 'options']);
    });

    it('offers no change to a fixed column of the Posters view the preset also holds', () => {
        header('title.title').dataset.titlesFixed = '1';
        const {menu} = openMenu(header('title.title'));
        expect([...menu.querySelectorAll('.menu-item')].map((item) => item.dataset.action)).not.toContain('remove');
    });

    it('removes the column from the tab and fetches the table where it stands', () => {
        choose(openMenu(header('title.title')).menu, 'remove');
        expect(shownKeys()).toEqual(['file.filename', 'file.file_size']);
        expect(dismissContextMenu).toHaveBeenCalled();
        expect(renderColumnPresetSelect).toHaveBeenCalled();
        expect(keepTreeAcrossReload).toHaveBeenCalled();
        expect(keepTableScroll).toHaveBeenCalled();
        expect(appState._historyReplaceNext).toBe(true);
        expect(fetchTable).toHaveBeenCalledTimes(1);
    });

    it('keeps the last column', () => {
        appState.columnPresets = [{id: '5', columns: [{key: 'title.title', enabled: true}]}];
        const {menu} = openMenu(header('title.title'));
        const item = [...menu.querySelectorAll('.menu-item')][1];
        expect(item.classList.contains('is-disabled')).toBe(true);
        expect(item.dataset.tooltip).toBe('The table shows one column at least');
        item.click();
        expect(fetchTable).not.toHaveBeenCalled();
        expect(document.querySelector('.ctx-menu')).not.toBeNull();
    });

    it('keeps a highlight toggled while the table was being fetched', () => {
        appState._tablePerfRequestSeq = 7;
        choose(openMenu(header('title.title')).menu, 'highlight');
        // The table that request 7 fetched before the toggle has no highlight.
        delete header('title.title').dataset.highlight;
        vi.clearAllMocks();
        redrawToggledHighlights();
        expect(header('title.title').dataset.highlight).toBe('1');
        expect(redrawCanvasColumns).toHaveBeenCalledOnce();
        // It is drawn once, so a later table is left as the server sent it.
        delete header('title.title').dataset.highlight;
        redrawToggledHighlights();
        expect(header('title.title').dataset.highlight).toBeUndefined();
    });

    it('takes off a highlight the table fetched before the toggle still has', () => {
        appState._tablePerfRequestSeq = 7;
        choose(openMenu(header('title.title')).menu, 'highlight');
        choose(openMenu(header('title.title')).menu, 'highlight');
        header('title.title').dataset.highlight = '1';
        redrawToggledHighlights();
        expect(header('title.title').dataset.highlight).toBeUndefined();
    });

    it('leaves a table fetched after the toggle as the server sent it', () => {
        appState._tablePerfRequestSeq = 7;
        choose(openMenu(header('title.title')).menu, 'highlight');
        delete header('title.title').dataset.highlight;
        appState._tablePerfRequestSeq = 8;
        vi.clearAllMocks();
        redrawToggledHighlights();
        expect(header('title.title').dataset.highlight).toBeUndefined();
        expect(redrawCanvasColumns).not.toHaveBeenCalled();
    });

    it('highlights without a fetch, and takes the highlight off again', () => {
        choose(openMenu(header('title.title')).menu, 'highlight');
        expect(header('title.title').dataset.highlight).toBe('1');
        expect(columnDraftHeld()).toBe(true);
        expect(redrawCanvasColumns).toHaveBeenCalledTimes(1);
        const {menu} = openMenu(header('title.title'));
        expect(menu.querySelector('[data-action="highlight"]').textContent).toContain('Remove Highlight');
        choose(menu, 'highlight');
        expect(header('title.title').dataset.highlight).toBeUndefined();
        expect(columnDraftHeld()).toBe(false);
        expect(fetchTable).not.toHaveBeenCalled();
    });

    it('fits the column, opens the builder, and opens the table options', () => {
        choose(openMenu(header('title.title')).menu, 'fit');
        expect(fitColumnToResidentRows).toHaveBeenCalledWith('title.title');
        choose(openMenu(header('title.title')).menu, 'builder');
        expect(openColumnBuilderFromSelect).toHaveBeenCalled();
        choose(openMenu(header('title.title')).menu, 'options');
        expect(openTableOptionsAt).toHaveBeenCalledWith(30, 40);
    });
});

describe('the picker fields', () => {
    it('name every available source and what the tab holds', () => {
        const fields = pickerFields(GROUPS, SAVED);
        expect(fields.map((field) => [field.key, field.state])).toEqual([
            ['file.filename', 'shown'], ['file.file_size', 'shown'], ['video.width', 'hidden'],
            ['tmdb_title.original_language', ''], ['audio.language', ''],
        ]);
    });

    it('call a renamed column by its own name and keep the field beside its source', () => {
        const field = pickerFields(GROUPS, SAVED).find((item) => item.key === 'video.width');
        expect(field).toMatchObject({label: 'Resolution', detail: 'Video: Width'});
        expect(matchPickerFields([field], 'width')).toHaveLength(1);
        expect(matchPickerFields([field], 'resol')).toHaveLength(1);
    });

    it('carry the help text of a field whose name does not say what it counts', () => {
        const groups = [{key: 'calc_file', label: 'Calc: File', options: [
            {key: 'entry_count', label: 'Episodes in File', column_key: 'calc_file.entry_count', help: 'Counts the episodes.'},
            {key: 'parse_state', label: 'Parse State', column_key: 'calc_file.parse_state'},
        ]}];
        expect(pickerFields(groups, SAVED).map((field) => field.help)).toEqual(['Counts the episodes.', '']);
    });

    it('match every word across the field and its source, best name first', () => {
        const fields = pickerFields(GROUPS, SAVED);
        expect(matchPickerFields(fields, 'language').map((field) => field.key)).toEqual(['audio.language', 'tmdb_title.original_language']);
        expect(matchPickerFields(fields, 'tmdb LANG').map((field) => field.key)).toEqual(['tmdb_title.original_language']);
        expect(matchPickerFields(fields, 'nothing')).toEqual([]);
    });
});

describe('the picker', () => {
    async function openPicker(cell = header('title.title')) {
        choose(openMenu(cell).menu, 'add');
        await flush();
        const menu = document.querySelector('.media-table-column-picker');
        const input = menu.querySelector('input');
        const type = (text) => {
            input.value = text;
            input.dispatchEvent(new Event('input', {bubbles: true}));
        };
        const press = (key) => input.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true}));
        return {menu, input, type, press, rows: () => [...menu.querySelectorAll('.menu-scroll .menu-item')]};
    }

    it('lists the hidden columns first and the rest under their source', async () => {
        const {menu, input, rows} = await openPicker();
        expect(menu.querySelector('.menu-heading--subject').textContent).toBe('Add Columnright of Title');
        expect(input.placeholder).toBe('Search 5 fields');
        expect([...menu.querySelectorAll('.menu-scroll .menu-heading')].map((node) => node.textContent))
            .toEqual(['Hidden Columns', 'File', 'Video', 'TMDB Title', 'Audio']);
        for (const heading of menu.querySelectorAll('.menu-scroll .menu-heading')) {
            expect(heading.outerHTML).toBe(columnCategoryHeadingHtml(heading.textContent));
        }
        expect(rows()[0].textContent).toContain('Resolution');
        expect(rows()[0].querySelector('.badge').textContent).toBe('Hidden');
    });

    it('adds the highlighted match right of the clicked column and points it out', async () => {
        const {type, press} = await openPicker();
        type('lang');
        press('ArrowDown');
        press('ArrowUp');
        press('Enter');
        expect(shownKeys()).toEqual(['file.filename', 'title.title', 'audio.language', 'file.file_size']);
        expect(appState.flashColumnKey).toBe('audio.language');
        expect(fetchTable).toHaveBeenCalledTimes(1);
    });

    it('checks a hidden column again', async () => {
        const {rows} = await openPicker();
        rows()[0].click();
        expect(shownKeys()).toEqual(['file.filename', 'title.title', 'video.width', 'file.file_size']);
    });

    it('refuses a column already in the table', async () => {
        const {type, rows, press} = await openPicker();
        type('filename');
        expect(rows()[0].classList.contains('is-disabled')).toBe(true);
        expect(rows()[0].dataset.tooltip).toBe('Already in the table');
        rows()[0].click();
        press('Enter');
        expect(fetchTable).not.toHaveBeenCalled();
    });

    it('says when no field matches', async () => {
        const {menu, type} = await openPicker();
        type('zzz');
        expect(menu.querySelector('.menu-scroll').textContent).toBe('No field matches.');
    });

    it('lands at the start from the checkbox header, and after the nearest preset column from another', async () => {
        const first = await openPicker(document.querySelector('.col-select'));
        expect(first.menu.querySelector('.menu-item-meta').textContent).toBe('at the start');
        const result = await openPicker(header('task_result.match'));
        expect(result.menu.querySelector('.menu-item-meta').textContent).toBe('right of Title');
    });

    it('says when the fields could not be loaded', async () => {
        const {loadColumnCatalog} = await import('app/builder-catalogs');
        vi.mocked(loadColumnCatalog).mockResolvedValue({ok: false});
        const {menu} = await openPicker();
        expect(menu.querySelector('.menu-scroll').textContent).toBe('The fields could not be loaded.');
        vi.mocked(loadColumnCatalog).mockResolvedValue({ok: true});
    });
});

describe('dragging a header', () => {
    const point = (type, clientX, target = document) => target.dispatchEvent(new PointerEvent(type, {bubbles: true, button: 0, clientX, clientY: 10}));
    const ghost = () => document.querySelector('.media-table-column-ghost');

    it('moves the column to the marked edge and sorts by nothing', () => {
        point('pointerdown', 320, header('file.file_size'));
        point('pointermove', 310);
        expect(ghost().textContent).toBe('File Size');
        point('pointermove', 110);
        expect(header('title.title').classList.contains('is-drag-over-before')).toBe(true);
        point('pointerup', 110);
        expect(shownKeys()).toEqual(['file.filename', 'file.file_size', 'title.title']);
        expect(fetchTable).toHaveBeenCalledTimes(1);
        expect(ghost()).toBeNull();
        expect(Number(header('file.file_size').dataset.justResizedUntil)).toBeGreaterThan(Date.now());
        expect(document.body.classList.contains('is-column-moving')).toBe(false);
    });

    it('is refused over a pinned column', () => {
        point('pointerdown', 120, header('title.title'));
        point('pointermove', 20);
        expect(ghost().classList.contains('is-refused')).toBe(true);
        expect(document.querySelector('.media-table-column-line').hidden).toBe(true);
        point('pointerup', 20);
        expect(fetchTable).not.toHaveBeenCalled();
    });

    it('is a click under the threshold, on the resize handle, and on a column the preset does not hold', () => {
        point('pointerdown', 120, header('title.title'));
        point('pointermove', 122);
        expect(ghost()).toBeNull();
        point('pointerup', 122);
        expect(header('title.title').dataset.justResizedUntil).toBeUndefined();
        point('pointerdown', 198, header('title.title').querySelector('.media-table-resize-handle'));
        point('pointermove', 260);
        expect(ghost()).toBeNull();
        point('pointerdown', 220, header('task_result.match'));
        point('pointermove', 310);
        expect(ghost()).toBeNull();
        point('pointerup', 310);
    });

    it('neither lifts nor takes a fixed column of the Posters view', () => {
        header('title.title').dataset.titlesFixed = '1';
        point('pointerdown', 120, header('title.title'));
        point('pointermove', 320);
        expect(ghost()).toBeNull();
        point('pointerup', 320);
        point('pointerdown', 320, header('file.file_size'));
        point('pointermove', 110);
        expect(header('title.title').classList.contains('is-drag-over-before')).toBe(false);
        point('pointerup', 110);
        expect(shownKeys()).toEqual(['file.filename', 'title.title', 'file.file_size']);
    });

    it('ends on Escape with nothing moved', () => {
        point('pointerdown', 320, header('file.file_size'));
        point('pointermove', 110);
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true, cancelable: true}));
        expect(ghost()).toBeNull();
        point('pointerup', 110);
        expect(fetchTable).not.toHaveBeenCalled();
        expect(Number(header('file.file_size').dataset.justResizedUntil)).toBeGreaterThan(Date.now());
    });
});

describe('the flash', () => {
    it('points out the added column once', () => {
        const grid = {flashColumn: vi.fn()};
        flashAddedColumn(grid);
        expect(grid.flashColumn).not.toHaveBeenCalled();
        appState.flashColumnKey = 'audio.language';
        flashAddedColumn(grid);
        flashAddedColumn(grid);
        expect(grid.flashColumn).toHaveBeenCalledTimes(1);
        expect(grid.flashColumn).toHaveBeenCalledWith('audio.language');
    });
});
