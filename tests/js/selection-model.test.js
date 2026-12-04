/**
 * Tests for selection-model.js. The single source of truth for Media Table
 * selection (files + folder-as-unit paths) and how the grid's selection view draws it.
 *
 * Mirrors: web/assets/js/app/selection-model.js
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { appState } from 'app/state';
import {
    normalizePath,
    isPathWithin,
    selectFile,
    deselectFile,
    toggleFile,
    selectFolder,
    deselectFolder,
    toggleFolder,
    clearAll,
    hasAnySelection,
    deriveFolderCheckboxState,
    applyModelToDom,
    getSelectionPayload,
    propagateSelectedFoldersToLoadedRows,
    rowIdOf,
    setSelectionView,
    syncMasterCheckbox,
} from 'app/selection-model';

let masterCb;

/**
 * The rows the grid holds, as the selection view it registers hands them out. Rows pushed later
 * stand for rows that arrive later.
 * @type {Array<{kind: 'file' | 'folder', id: number | string, path: string}>}
 */
let held = [];
let view;

/** @param {number} id @param {string} path */
const file = (id, path) => ({kind: 'file', id, path});
/** @param {string} path */
const folder = (path) => ({kind: 'folder', id: path, path});

function setupWrapper() {
    // The master "select all" checkbox lives in the table's header.
    masterCb = document.createElement('input');
    masterCb.type = 'checkbox';
    masterCb.id = 'select-all-cb';
    document.body.appendChild(masterCb);
    held = [];
    view = {
        fileRows: () => held.filter((row) => row.kind === 'file'),
        allRows: () => held,
        totalRows: () => held.length,
        applied: vi.fn(),
    };
    setSelectionView(view);
}

beforeEach(() => {
    setupWrapper();
    appState.selectedRowIds = new Set();
    appState.selectedFolderPaths = new Set();
    appState.selectedFileIdToPath = new Map();
    appState.selectAllMatching = false;
});

afterEach(() => {
    setSelectionView(null);
    document.querySelectorAll('#select-all-cb').forEach((el) => el.remove());
});

// normalizePath / isPathWithin

describe('normalizePath()', () => {
    it('strips a trailing forward slash', () => {
        expect(normalizePath('/media/Show/')).toBe('/media/Show');
    });

    it('strips a trailing backslash', () => {
        expect(normalizePath('/media/Show\\')).toBe('/media/Show');
    });

    it('trims surrounding whitespace', () => {
        expect(normalizePath('  /media/Show  ')).toBe('/media/Show');
    });

    it('returns empty string for null/undefined', () => {
        expect(normalizePath(null)).toBe('');
        expect(normalizePath(undefined)).toBe('');
    });
});

describe('isPathWithin()', () => {
    it('is true for an identical path', () => {
        expect(isPathWithin('/media/Show', '/media/Show')).toBe(true);
    });

    it('is true for a nested descendant', () => {
        expect(isPathWithin('/media/Show/S01/e1.mkv', '/media/Show')).toBe(true);
    });

    it('is false for a sibling that merely shares a string prefix', () => {
        // Guards against the classic "/media/Show" matching "/media/ShowToo" bug.
        expect(isPathWithin('/media/ShowToo/e1.mkv', '/media/Show')).toBe(false);
    });

    it('is false for unrelated paths', () => {
        expect(isPathWithin('/other/e1.mkv', '/media/Show')).toBe(false);
    });
});

// mutators

describe('selectFile() / deselectFile() / toggleFile()', () => {
    it('selectFile adds the id and records its path', () => {
        selectFile(1, '/media/Show/e1.mkv');
        expect(appState.selectedRowIds.has(1)).toBe(true);
        expect(appState.selectedFileIdToPath.get(1)).toBe('/media/Show/e1.mkv');
    });

    it('deselectFile removes the id, its path, and invalidates selectAllMatching', () => {
        selectFile(1, '/media/Show/e1.mkv');
        appState.selectAllMatching = true;
        deselectFile(1);
        expect(appState.selectedRowIds.has(1)).toBe(false);
        expect(appState.selectedFileIdToPath.has(1)).toBe(false);
        expect(appState.selectAllMatching).toBe(false);
    });

    it('toggleFile(id, false) deselects', () => {
        selectFile(1, '/x');
        toggleFile(1, false);
        expect(appState.selectedRowIds.has(1)).toBe(false);
    });

    it('toggleFile(id, true) selects', () => {
        toggleFile(2, true, '/y');
        expect(appState.selectedRowIds.has(2)).toBe(true);
        expect(appState.selectedFileIdToPath.get(2)).toBe('/y');
    });
});

describe('selectFolder() / deselectFolder() / toggleFolder()', () => {
    it('normalizes the path when adding', () => {
        selectFolder('/media/Show/');
        expect(appState.selectedFolderPaths.has('/media/Show')).toBe(true);
    });

    it('deselectFolder removes the path and invalidates selectAllMatching', () => {
        selectFolder('/media/Show');
        appState.selectAllMatching = true;
        deselectFolder('/media/Show');
        expect(appState.selectedFolderPaths.has('/media/Show')).toBe(false);
        expect(appState.selectAllMatching).toBe(false);
    });

    it('toggleFolder(path, false) deselects', () => {
        selectFolder('/media/Show');
        toggleFolder('/media/Show', false);
        expect(appState.selectedFolderPaths.has('/media/Show')).toBe(false);
    });
});

describe('clearAll()', () => {
    it('clears every selection field', () => {
        selectFile(1, '/x');
        selectFolder('/media/Show');
        appState.selectAllMatching = true;
        clearAll();
        expect(appState.selectedRowIds.size).toBe(0);
        expect(appState.selectedFolderPaths.size).toBe(0);
        expect(appState.selectedFileIdToPath.size).toBe(0);
        expect(appState.selectAllMatching).toBe(false);
    });
});

describe('hasAnySelection()', () => {
    it('is false when nothing is selected', () => {
        expect(hasAnySelection()).toBe(false);
    });

    it('is true when a file is selected', () => {
        selectFile(1, '/x');
        expect(hasAnySelection()).toBe(true);
    });

    it('is true when a folder is selected', () => {
        selectFolder('/media/Show');
        expect(hasAnySelection()).toBe(true);
    });

    it('is true when selectAllMatching', () => {
        appState.selectAllMatching = true;
        expect(hasAnySelection()).toBe(true);
    });
});

// file-level derivation

describe('selectFolder() and the held rows', () => {
    it('materializes the held descendant rows into id selections', () => {
        held.push(file(2, '/media/Show/S01/e1.mkv'));
        selectFolder('/media/Show');
        expect(appState.selectedRowIds.has(2)).toBe(true);
        expect(appState.selectedFileIdToPath.get(2)).toBe('/media/Show/S01/e1.mkv');
    });

    it('does not materialize a descendant the grid does not hold', () => {
        selectFolder('/media/Show');
        expect(appState.selectedRowIds.size).toBe(0);
    });

    it('leaves a sibling folder that shares a string prefix alone', () => {
        held.push(file(3, '/media/ShowToo/e1.mkv'));
        selectFolder('/media/Show');
        expect(appState.selectedRowIds.has(3)).toBe(false);
    });

    it('rowIdOf reads the numeric row id from a copy of a grid row', () => {
        const row = document.createElement('tr');
        row.dataset.rowId = '9';
        expect(rowIdOf(row)).toBe(9);
    });
});

// folder tri-state derivation

describe('deriveFolderCheckboxState()', () => {
    it('is unchecked when nothing is selected', () => {
        expect(deriveFolderCheckboxState('/media/Show')).toBe('unchecked');
    });

    it('is checked when the folder itself is selected', () => {
        selectFolder('/media/Show');
        expect(deriveFolderCheckboxState('/media/Show')).toBe('checked');
    });

    it('is checked when an ancestor folder is selected', () => {
        selectFolder('/media');
        expect(deriveFolderCheckboxState('/media/Show')).toBe('checked');
    });

    it('is checked for every folder when selectAllMatching', () => {
        appState.selectAllMatching = true;
        expect(deriveFolderCheckboxState('/media/Show')).toBe('checked');
    });

    it('is indeterminate when a nested folder is individually selected', () => {
        selectFolder('/media/Show/S01');
        expect(deriveFolderCheckboxState('/media/Show')).toBe('indeterminate');
    });

    it('is indeterminate when a known file under it is individually selected', () => {
        selectFile(1, '/media/Show/e1.mkv');
        expect(deriveFolderCheckboxState('/media/Show')).toBe('indeterminate');
    });

    it('is unaffected by a sibling folder with a shared string prefix', () => {
        selectFolder('/media/ShowToo');
        expect(deriveFolderCheckboxState('/media/Show')).toBe('unchecked');
    });

    it('handles paths with characters that would need CSS.escape() in a selector-based lookup', () => {
        // This module derives state from path-string comparison, not DOM
        // selectors, so no escaping is needed. This locks in that guarantee.
        const trickyPath = '/media/Show: "Special" (2020)';
        selectFile(1, trickyPath + '/e1.mkv');
        expect(deriveFolderCheckboxState(trickyPath)).toBe('indeterminate');
    });
});

// DOM derivation

describe('applyModelToDom()', () => {
    it('has the grid draw the selection again and records the paths of held selected files', () => {
        held.push(file(1, '/media/e1.mkv'), file(2, '/media/e2.mkv'));
        appState.selectedRowIds.add(1);

        applyModelToDom();

        expect(view.applied).toHaveBeenCalledTimes(1);
        expect(appState.selectedFileIdToPath.get(1)).toBe('/media/e1.mkv');
        expect(appState.selectedFileIdToPath.has(2)).toBe(false);
    });

    it('materializes the rows that arrived under a selected folder when asked to propagate', () => {
        toggleFolder('/media/Show', true);
        held.push(file(5, '/media/Show/e5.mkv'));

        applyModelToDom();
        expect(appState.selectedRowIds.has(5)).toBe(false);

        applyModelToDom(true);
        expect(appState.selectedRowIds.has(5)).toBe(true);
    });

    it('sets the master checkbox checked when every held row is selected', () => {
        held.push(folder('/media/Show'), file(1, '/media/Show/e1.mkv'));
        toggleFolder('/media/Show', true);

        applyModelToDom();

        expect(masterCb.checked).toBe(true);
        expect(masterCb.indeterminate).toBe(false);
    });

    it('sets the master checkbox indeterminate when only some rows are selected', () => {
        held.push(file(1, '/media/e1.mkv'), file(2, '/media/e2.mkv'));
        appState.selectedRowIds.add(1);

        applyModelToDom();

        expect(masterCb.checked).toBe(false);
        expect(masterCb.indeterminate).toBe(true);
    });

    it('clears the master checkbox when nothing is selected', () => {
        held.push(file(1, '/media/e1.mkv'));
        masterCb.checked = true;
        masterCb.indeterminate = true;

        applyModelToDom();

        expect(masterCb.checked).toBe(false);
        expect(masterCb.indeterminate).toBe(false);
    });

    it('checks the master checkbox when selectAllMatching is active even with no rows held', () => {
        appState.selectAllMatching = true;

        applyModelToDom();

        expect(masterCb.checked).toBe(true);
        expect(masterCb.indeterminate).toBe(false);
    });

    it('checks the master checkbox only for a select all on a page with no grid', () => {
        setSelectionView(null);
        appState.selectedRowIds.add(1);

        syncMasterCheckbox();
        expect(masterCb.checked).toBe(false);

        appState.selectAllMatching = true;
        syncMasterCheckbox();
        expect(masterCb.checked).toBe(true);
    });
});

describe('folder selection is individually uncheckable', () => {
    it('unchecking one file under a selected folder sticks (folder downgrades, siblings stay)', () => {
        held.push(folder('/media/Show'), file(1, '/media/Show/e1.mkv'), file(2, '/media/Show/e2.mkv'), file(3, '/media/Show/e3.mkv'));

        toggleFolder('/media/Show', true);
        applyModelToDom();
        expect([...appState.selectedRowIds].sort()).toEqual([1, 2, 3]);

        // Uncheck the middle file, as a click on its checkbox does.
        toggleFile(2, false, '/media/Show/e2.mkv');
        applyModelToDom(true);

        // It stays unchecked, its siblings stay checked, and the folder is indeterminate.
        expect([...appState.selectedRowIds].sort()).toEqual([1, 3]);
        expect(deriveFolderCheckboxState('/media/Show')).toBe('indeterminate');
        expect(masterCb.indeterminate).toBe(true);
    });

    it('propagateSelectedFoldersToLoadedRows materializes rows that arrive later', () => {
        held.push(file(1, '/media/Show/e1.mkv'));
        toggleFolder('/media/Show', true);
        expect(appState.selectedRowIds.has(1)).toBe(true);

        held.push(file(2, '/media/Show/e2.mkv'));
        expect(appState.selectedRowIds.has(2)).toBe(false);

        propagateSelectedFoldersToLoadedRows();
        expect(appState.selectedRowIds.has(2)).toBe(true);
    });
});

// payload

describe('getSelectionPayload()', () => {
    it('returns files and folders as plain arrays', () => {
        selectFile(1, '/x');
        selectFile(2, '/y');
        selectFolder('/media/Show');

        const payload = getSelectionPayload();

        expect(payload.files.sort()).toEqual([1, 2]);
        expect(payload.folders).toEqual(['/media/Show']);
    });

    it('returns empty arrays when nothing is selected', () => {
        const payload = getSelectionPayload();
        expect(payload.files).toEqual([]);
        expect(payload.folders).toEqual([]);
    });

    it('excludes files covered by a selected folder (sent as the folder unit), then includes them as loose files once the folder is downgraded', () => {
        held.push(folder('/media/Show'), file(1, '/media/Show/e1.mkv'), file(2, '/media/Show/e2.mkv'));
        toggleFolder('/media/Show', true);

        // Folder is a unit: its materialized files are NOT double-sent.
        let payload = getSelectionPayload();
        expect(payload.folders).toEqual(['/media/Show']);
        expect(payload.files).toEqual([]);

        // Uncheck one file → folder downgrades → remaining file becomes loose.
        toggleFile(1, false, '/media/Show/e1.mkv');
        payload = getSelectionPayload();
        expect(payload.folders).toEqual([]);
        expect(payload.files).toEqual([2]);
    });
});
