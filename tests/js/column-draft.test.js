/** Tests the tab's unsaved change to its column preset. */

import {beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/control-registry', () => ({
    getDescriptor: (key) => ({key, domId: {column_preset: 'table-preset', posters_column_preset: 'titles-preset'}[key] ?? key.replace('_', '-')}),
    parkShownColumnPreset: () => {
    },
    readControlValue: (descriptor) => document.getElementById(descriptor.domId).value,
    writeControlValue: (descriptor, value) => {
        document.getElementById(descriptor.domId).value = value;
    },
}));

import {
    applyColumnDraft,
    clearColumnDraft,
    columnDraftHeld,
    columnMayMoveBeside,
    dropForeignColumnDraft,
    encodeColumnDraft,
    restoreColumnDraft,
    setTabColumns,
    tabColumns,
    withColumnAdded,
    withColumnHidden,
    withColumnMoved,
    withHighlightToggled,
} from 'app/column-draft';
import {appState} from 'app/state';

const STORAGE_KEY = 'media_table.column_draft';
const SAVED = [
    {key: 'file.filename', label: 'Name', pinned: true, enabled: true},
    {key: 'title.title', pinned: false, enabled: true, sort: 'asc'},
    {key: 'video.width', label: 'Resolution', pinned: false, enabled: false},
    {key: 'file.file_size', pinned: false, enabled: true},
];
const keys = (columns) => columns.map((column) => (column.enabled === false ? '-' : '') + column.key);
const control = () => document.getElementById('column-draft').value;

beforeEach(() => {
    document.body.innerHTML = '<input type="hidden" id="column-draft"><input id="table-preset"><input id="titles-preset" value="6">';
    window.history.replaceState(null, '', '/media');
    appState.columnPresets = [{id: '5', name: 'Codec Audit', columns: SAVED}, {id: '6', name: 'Other', columns: SAVED}];
    appState.currentColumnPresetId = '5';
    window.mediaUiBootstrap = {builtInColumns: {
        __none__: [{key: 'file.filename', pinned: true, enabled: true}, {key: 'file.file_size', pinned: false, enabled: true}],
    }};
    clearColumnDraft();
});

describe('the request form', () => {
    it('leads each key with its pin, hidden, and highlight marks', () => {
        expect(encodeColumnDraft([
            {key: 'a.a', pinned: true, enabled: false, highlight: true},
            {key: 'b.b', enabled: true},
        ])).toBe('^-*a.a,b.b');
    });

    it('reads its own form back over the saved settings', () => {
        const columns = applyColumnDraft(SAVED, '^*file.filename,video.width,-title.title,audio.format');
        expect(columns[0]).toMatchObject({key: 'file.filename', label: 'Name', pinned: true, enabled: true, highlight: true});
        expect(columns[1]).toMatchObject({label: 'Resolution', enabled: true});
        expect(columns[2].enabled).toBe(false);
        // A preset sorts by a column it shows.
        expect(columns[2]).not.toHaveProperty('sort');
        expect(columns[3]).toEqual({key: 'audio.format', pinned: false, enabled: true, highlight: false});
        expect(encodeColumnDraft(columns)).toBe('^*file.filename,video.width,-title.title,audio.format');
    });

    it('drops an empty token', () => {
        expect(applyColumnDraft(SAVED, ' ,^-,title.title')).toHaveLength(1);
    });
});

describe('holding a draft', () => {
    it('writes the control and the tab, and reads back as the tab columns', () => {
        setTabColumns(withColumnHidden(tabColumns(), 'title.title'));
        expect(columnDraftHeld()).toBe(true);
        expect(control()).toBe('5:^file.filename,-title.title,-video.width,file.file_size');
        expect(JSON.parse(sessionStorage.getItem(STORAGE_KEY))).toEqual({5: '^file.filename,-title.title,-video.width,file.file_size'});
        expect(keys(tabColumns())).toEqual(['file.filename', '-title.title', '-video.width', 'file.file_size']);
        expect(keys(tabColumns('6'))).toEqual(['file.filename', 'title.title', '-video.width', 'file.file_size']);
    });

    it('is no draft once the columns are back to what the preset holds', () => {
        setTabColumns(withHighlightToggled(tabColumns(), 'title.title'));
        expect(columnDraftHeld()).toBe(true);
        setTabColumns(withHighlightToggled(tabColumns(), 'title.title'));
        expect(columnDraftHeld()).toBe(false);
        expect(control()).toBe('');
        expect(sessionStorage.getItem(STORAGE_KEY)).toBeNull();
    });

    it('holds a draft of the built-in layout', () => {
        appState.currentColumnPresetId = '__none__';
        setTabColumns(withColumnHidden(tabColumns(), 'file.file_size'));
        expect(columnDraftHeld('__none__')).toBe(true);
        expect(columnDraftHeld('5')).toBe(false);
    });

    it('keeps a draft of the Posters view beside one of the other views', () => {
        setTabColumns(withColumnHidden(tabColumns(), 'title.title'));
        document.getElementById('table-preset').value = '5';
        appState.currentColumnPresetId = '6';
        dropForeignColumnDraft();
        setTabColumns(withColumnHidden(tabColumns(), 'file.file_size'));
        expect(control()).toBe('5:^file.filename,-title.title,-video.width,file.file_size;6:^file.filename,title.title,-video.width,-file.file_size');
        clearColumnDraft();
        expect(columnDraftHeld('6')).toBe(false);
        expect(columnDraftHeld('5')).toBe(true);
        appState.currentColumnPresetId = '5';
        clearColumnDraft();
    });

    it('never changes the saved columns', () => {
        tabColumns()[0].label = 'Changed';
        expect(SAVED[0].label).toBe('Name');
    });

    it('drops a draft of a preset the table no longer shows', () => {
        setTabColumns(withColumnHidden(tabColumns(), 'title.title'));
        dropForeignColumnDraft();
        expect(columnDraftHeld()).toBe(true);
        appState.currentColumnPresetId = '6';
        dropForeignColumnDraft();
        expect(columnDraftHeld('5')).toBe(false);
        expect(control()).toBe('');
    });
});

describe('after a reload', () => {
    const store = (value) => sessionStorage.setItem(STORAGE_KEY, JSON.stringify(value));

    it('takes up the stored draft and names its preset', () => {
        document.getElementById('titles-preset').value = '';
        store({6: 'title.title,^file.filename'});
        expect(restoreColumnDraft()).toBe('6');
        expect(columnDraftHeld('6')).toBe(true);
        expect(control()).toBe('6:title.title,^file.filename');
    });

    it('takes up a draft of the preset the table does not show now and stays', () => {
        store({6: '^file.filename'});
        expect(restoreColumnDraft()).toBeNull();
        expect(columnDraftHeld('6')).toBe(true);
    });

    it('drops a draft of a preset that is gone', () => {
        store({99: 'title.title'});
        expect(restoreColumnDraft()).toBeNull();
        expect(sessionStorage.getItem(STORAGE_KEY)).toBeNull();
    });

    it('drops a draft the preset has caught up with', () => {
        store({5: encodeColumnDraft(SAVED)});
        expect(restoreColumnDraft()).toBeNull();
        expect(sessionStorage.getItem(STORAGE_KEY)).toBeNull();
    });

    it('gives way to another preset the address names', () => {
        store({5: 'title.title'});
        window.history.replaceState(null, '', '/media?column_preset_id=6');
        expect(restoreColumnDraft()).toBeNull();
        store({5: 'title.title'});
        window.history.replaceState(null, '', '/media?column_preset_id=5');
        expect(restoreColumnDraft()).toBe('5');
    });

    it.each(['not json', '{}', 'null', '{"5":7}', '{"5":""}', '{"presetId":"5","draft":"title.title"}'])('ignores %s', (raw) => {
        sessionStorage.setItem(STORAGE_KEY, raw);
        expect(restoreColumnDraft()).toBeNull();
        expect(columnDraftHeld()).toBe(false);
    });
});

describe('adding a column', () => {
    it('lands right of the clicked column', () => {
        expect(keys(withColumnAdded(SAVED, 'audio.format', 'title.title')))
            .toEqual(['file.filename', 'title.title', 'audio.format', '-video.width', 'file.file_size']);
    });

    it('shows a hidden column again where it was asked for, with its settings', () => {
        const columns = withColumnAdded(SAVED, 'video.width', 'file.file_size');
        expect(keys(columns)).toEqual(['file.filename', 'title.title', 'file.file_size', 'video.width']);
        expect(columns[3].label).toBe('Resolution');
    });

    it('lands at the start with no column before it, pinned inside the pinned block', () => {
        const columns = withColumnAdded(SAVED, 'audio.format', '');
        expect(columns[0]).toMatchObject({key: 'audio.format', pinned: true});
    });

    it('is not pinned after the last pinned column', () => {
        expect(withColumnAdded(SAVED, 'audio.format', 'file.filename')[1]).toMatchObject({key: 'audio.format', pinned: false});
    });

    it('does nothing for a column already shown', () => {
        expect(withColumnAdded(SAVED, 'title.title', 'file.filename')).toBeNull();
    });
});

describe('hiding a column', () => {
    it('keeps it in the list and drops its sort', () => {
        const columns = withColumnHidden(SAVED, 'title.title');
        expect(columns).toHaveLength(4);
        expect(columns[1]).toEqual({key: 'title.title', pinned: false, enabled: false});
    });

    it('keeps the last shown column shown', () => {
        expect(withColumnHidden([{key: 'a.a', enabled: true}, {key: 'b.b', enabled: false}], 'a.a')).toBeNull();
        expect(withColumnHidden(SAVED, 'no.such')).toBeNull();
    });
});

describe('moving a column', () => {
    it('lands before or after the target, past a hidden column between them', () => {
        expect(keys(withColumnMoved(SAVED, 'file.file_size', 'title.title', false, true)))
            .toEqual(['file.filename', 'file.file_size', 'title.title', '-video.width']);
        expect(keys(withColumnMoved(SAVED, 'title.title', 'file.file_size', true, true)))
            .toEqual(['file.filename', '-video.width', 'file.file_size', 'title.title']);
    });

    it('stays among the pinned or the unpinned', () => {
        expect(columnMayMoveBeside(SAVED, 'title.title', 'file.filename', true)).toBe(false);
        expect(withColumnMoved(SAVED, 'title.title', 'file.filename', false, true)).toBeNull();
        expect(columnMayMoveBeside(SAVED, 'title.title', 'title.title', true)).toBe(false);
        expect(columnMayMoveBeside(SAVED, 'title.title', 'no.such', true)).toBe(false);
    });

    it('crosses the pinned edge while no column is drawn pinned, and its pin follows the place', () => {
        const front = withColumnMoved(SAVED, 'title.title', 'file.filename', false, false);
        expect(front[0]).toMatchObject({key: 'title.title', pinned: true});
        const back = withColumnMoved(SAVED, 'file.filename', 'file.file_size', true, false);
        expect(back[3]).toMatchObject({key: 'file.filename', pinned: false});
    });

    it('does nothing when the shown columns keep their order', () => {
        expect(withColumnMoved(SAVED, 'title.title', 'file.file_size', false, true)).toBeNull();
    });
});
