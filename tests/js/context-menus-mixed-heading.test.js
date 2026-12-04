/**
 * The heading of a mixed selection's menu.
 *
 * The heading counts the selected files the way the selection band does, from the count the
 * server answers, because only the server knows how many files a selected folder holds. A menu
 * opened before that answer arrives writes no number, since the files selected on their own
 * are not the files the selection covers, and it says the count when the answer arrives.
 *
 * Mirrors: web/assets/js/app/context-menus.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));

vi.mock('app/task-picker', async (importOriginal) => ({
    ...(await importOriginal()),
    openTaskPicker: vi.fn(),
    launchPinnedTask: vi.fn(),
}));

import {dismissContextMenu, showMixedContextMenu} from 'app/context-menus';
import {refreshSelectionSummary, resetSelectionSummaryCache} from 'app/selection-summary';
import {appState} from 'app/state';

/** @returns {string} */
function heading() {
    return document.querySelector('.menu-heading')?.textContent ?? '';
}

function openMenu() {
    showMixedContextMenu(
        20,
        20,
        [{type: 'file', id: 7, path: '/library/Shows/Episode.mkv'}, {type: 'folder', path: '/library/Show', name: 'Show'}],
        [{id: 7, path: '/library/Shows/Episode.mkv'}],
        [{path: '/library/Show'}],
    );
}

describe('the heading of a mixed selection menu', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ok: true, files: 9, folders: 1, size: '4.20 GB'}),
        })));
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv"></tr>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
            </tbody></table></div>`;
        resetSelectionSummaryCache();
        appState.selectedRowIds.add(7);
        appState.selectedFileIdToPath.set(7, '/library/Shows/Episode.mkv');
        appState.selectedFolderPaths.add('/library/Show');
    });

    afterEach(() => {
        dismissContextMenu();
        resetSelectionSummaryCache();
        appState.selectedRowIds.clear();
        appState.selectedFileIdToPath.clear();
        appState.selectedFolderPaths.clear();
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    it('writes no number before the count arrives, and the count once it does', async () => {
        // The selection band asks for the count on every selection change.
        refreshSelectionSummary(() => {});
        openMenu();

        expect(heading()).not.toMatch(/\d/);
        expect(heading()).not.toBe('');

        await vi.runAllTimersAsync();

        expect(heading()).toBe('9 files selected across 1 folder');
        expect(document.querySelector('.menu-heading')?.getAttribute('title')).toBe('9 files selected across 1 folder');
    });

    it('says the count at once when it has already arrived', async () => {
        refreshSelectionSummary(() => {});
        await vi.runAllTimersAsync();
        openMenu();

        expect(heading()).toBe('9 files selected across 1 folder');
    });

    it('leaves a menu that has closed alone when the count arrives', async () => {
        refreshSelectionSummary(() => {});
        openMenu();
        const stale = document.querySelector('.menu-heading');
        dismissContextMenu();

        await vi.runAllTimersAsync();

        expect(stale?.textContent).not.toMatch(/\d/);
    });
});
