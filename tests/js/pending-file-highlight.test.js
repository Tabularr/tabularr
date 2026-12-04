/**
 * Tests which row a picked file opens once the table holds its rows.
 *
 * Mirrors: web/assets/js/app/global-events.js
 */

import {beforeEach, describe, expect, it, vi} from 'vitest';

const grid = {
    /** @type {any[]} */
    rows: [],
    heldRows: () => grid.rows,
    /** @param {string} id */
    indexOfId: (id) => grid.rows.findIndex((row) => row.id === id),
    scrollToIndex: vi.fn(),
};

vi.mock('app/media-grid', async (importOriginal) => ({...(await importOriginal()), getMediaGrid: () => grid}));
vi.mock('app/detail-panel', async (importOriginal) => ({...(await importOriginal()), openDetailForFile: vi.fn()}));
vi.mock('app/row-focus', async (importOriginal) => ({...(await importOriginal()), focusRowKey: vi.fn()}));

import {openDetailForFile} from 'app/detail-panel';
import {applyPendingFileHighlight} from 'app/global-events';
import {appState} from 'app/state';

/** @param {string} id @param {string} path */
function row(id, path) {
    return {kind: 'file', id, attrs: {filename: path.slice(path.lastIndexOf('/') + 1), file_path: path}};
}

beforeEach(() => {
    vi.clearAllMocks();
    grid.rows = [row('11', '/tv/Show/Season 01/theme.mp3'), row('12', '/tv/Show/Season 02/theme.mp3')];
});

describe('a picked file', () => {
    it('opens by its id when another folder of the title holds the same filename', () => {
        appState._pendingFileHighlight = {filename: 'theme.mp3', fullPath: '/tv/Show/Season 02/theme.mp3', dirPath: '/tv/Show', fileId: 12};

        expect(applyPendingFileHighlight(true)).toBe(true);
        expect(openDetailForFile).toHaveBeenCalledExactlyOnceWith(12);
        expect(grid.scrollToIndex).toHaveBeenCalledWith(1);
        expect(appState._pendingFileHighlight).toBeNull();
    });

    it('opens by its id when no path names it', () => {
        appState._pendingFileHighlight = {filename: '', fullPath: '', dirPath: '/tv/Show', fileId: 12};

        expect(applyPendingFileHighlight(true)).toBe(true);
        expect(openDetailForFile).toHaveBeenCalledExactlyOnceWith(12);
    });

    it('opens its details although no held row is the file, once no later rows can be', () => {
        appState._pendingFileHighlight = {filename: 'theme.mp3', fullPath: '/tv/Show/Season 03/theme.mp3', dirPath: '/tv/Show', fileId: 13};

        expect(applyPendingFileHighlight()).toBe(false);
        expect(openDetailForFile).not.toHaveBeenCalled();
        expect(applyPendingFileHighlight(true)).toBe(true);
        expect(openDetailForFile).toHaveBeenCalledExactlyOnceWith(13);
    });

    it('opens by its filename when a typed path names it and no id does', () => {
        appState._pendingFileHighlight = {filename: 'theme.mp3', fullPath: '/tv/Show/Season 01/theme.mp3', dirPath: '/tv/Show/Season 01'};

        expect(applyPendingFileHighlight(true)).toBe(true);
        expect(openDetailForFile).toHaveBeenCalledExactlyOnceWith(11);
    });
});
