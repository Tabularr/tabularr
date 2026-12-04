/**
 * The media table's selection as paths, read from the model.
 *
 * Mirrors: web/assets/js/app/selection-paths.js
 */

import {beforeEach, describe, expect, it} from 'vitest';

import {applyModelToDom, selectFile, setSelectionView} from 'app/selection-model';
import {
    SELECTION_PATHS_MAX,
    fileCount,
    rootsAmong,
    selectionEntries,
} from 'app/selection-paths';
import {appState} from 'app/state';

beforeEach(() => {
    appState.selectedRowIds.clear();
    appState.selectedFolderPaths.clear();
    appState.selectedFileIdToPath.clear();
    appState.selectAllMatching = false;
    document.body.innerHTML = '';
});

describe('selectionEntries', () => {
    it('lists folders and files from the model with no row in the DOM', () => {
        appState.selectedFolderPaths.add('/media/Show');
        selectFile(1, '/media/Movies/a.mkv');
        selectFile(2, '/media/Movies/b.mkv');

        expect(selectionEntries()).toEqual({
            entries: [
                {path: '/media/Show', id: null},
                {path: '/media/Movies/a.mkv', id: 1},
                {path: '/media/Movies/b.mkv', id: 2},
            ],
            unknownIds: [],
            allMatching: false,
        });
    });

    /** Select all and a Shift range can check ids whose rows never rendered. */
    it('returns the ids with no known path apart from the entries', () => {
        selectFile(1, '/media/a.mkv');
        selectFile(2);
        selectFile(3);
        appState.selectAllMatching = true;

        const {entries, unknownIds, allMatching} = selectionEntries();

        expect(entries).toEqual([{path: '/media/a.mkv', id: 1}]);
        expect(unknownIds).toEqual([2, 3]);
        expect(allMatching).toBe(true);
    });

    /**
     * A row that arrives live after select all is checked by the flag and has no id in the
     * list the server returned. A drag started from another row must still carry it.
     */
    it('carries a row the grid holds after select all fetched its ids', () => {
        const rows = [{kind: 'file', id: 1, path: '/media/a.mkv'}, {kind: 'file', id: 99, path: '/media/new.mkv'}];
        setSelectionView({fileRows: () => rows, allRows: () => null, totalRows: () => 2, applied: () => {}});
        selectFile(1, '/media/a.mkv');
        appState.selectAllMatching = true;
        applyModelToDom();
        setSelectionView(null);

        expect(selectionEntries().entries).toEqual([
            {path: '/media/a.mkv', id: 1},
            {path: '/media/new.mkv', id: 99},
        ]);
    });

    it('lists only the checked ids when select all is off', () => {
        selectFile(1, '/media/a.mkv');
        appState.selectedFileIdToPath.set(99, '/media/stale.mkv');

        expect(selectionEntries().entries).toEqual([{path: '/media/a.mkv', id: 1}]);
    });

    it('folds the files a selected folder already carries', () => {
        appState.selectedFolderPaths.add('/media/Show');
        selectFile(1, '/media/Show/Season 01/a.mkv');
        selectFile(2, '/media/Other/b.mkv');

        expect(selectionEntries().entries.map((entry) => entry.path))
            .toEqual(['/media/Show', '/media/Other/b.mkv']);
    });
});

describe('rootsAmong', () => {
    it('drops nested folders and duplicates, and keeps a name that only starts the same', () => {
        const roots = rootsAmong([
            {path: '/media/Shows', id: null},
            {path: '/media/Shows/Season 01', id: null},
            {path: '/media/Shows 2/a.mkv', id: 1},
            {path: '/media/Shows 2/a.mkv', id: 1},
            {path: '', id: 2},
        ]);

        expect(roots.map((entry) => entry.path)).toEqual(['/media/Shows', '/media/Shows 2/a.mkv']);
    });

    it('folds a back-slashed path into its folder', () => {
        const roots = rootsAmong([
            {path: 'D:\\Shows\\Season 01', id: null},
            {path: 'D:\\Shows\\Season 01\\a.mkv', id: 7},
        ]);

        expect(roots).toEqual([{path: 'D:\\Shows\\Season 01', id: null}]);
    });
});

describe('fileCount', () => {
    it('writes the noun and groups the digits', () => {
        expect(fileCount(1)).toBe('1 file');
        expect(fileCount(2404)).toBe('2,404 files');
        expect(fileCount(SELECTION_PATHS_MAX)).toBe('10,000 files');
    });
});
