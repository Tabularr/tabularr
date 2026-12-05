/**
 * The context menus under library access.
 *
 * Nothing is hidden. A file change that cannot happen keeps its row and carries the reason
 * as its title, which is the shape a deleted file already had, and what tells the reader
 * the feature exists and where to go to get it back.
 *
 * The distinction these tests are here for is between an item that changes the files in
 * front of the reader and one that writes a new file somewhere they pick. Copying out of a
 * read-only library into a writable one is allowed all the way down, so the menu must not
 * take it away.
 *
 * Mirrors: web/assets/js/app/context-menus.js
 */

import {afterEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));

vi.mock('app/task-picker', async (importOriginal) => ({
    ...(await importOriginal()),
    openTaskPicker: vi.fn(),
    launchPinnedTask: vi.fn(),
}));

import {showContextMenu, showFolderContextMenu, showMixedContextMenu} from 'app/context-menus';
import {appState} from 'app/state';

const GLOBAL = 'Library Access is read only';
const LIBRARY = 'This library is read only';
const NOT_WRITABLE = 'Tabularr cannot write to this library';

/** @param {string} action */
function item(action) {
    return document.querySelector(`[data-action="${action}"]`);
}

/** @param {string} action */
function disabledReason(action) {
    const el = item(action);
    if (el === null) {
        return null;
    }

    return el.classList.contains('is-disabled') ? (el.getAttribute('data-tooltip') ?? '') : '';
}

/** @param {{install?: string, rows?: string}} options */
function table({install = '0', rows = ''} = {}) {
    document.body.dataset.libraryReadOnly = install;
    document.body.innerHTML = `
        <div id="media-table-wrapper"><table><tbody>
            <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv"${rows}></tr>
            <tr class="media-row" data-row-id="8" data-file-path="/library/Shows/Other.mkv"${rows}></tr>
            <tr class="folder-row" data-path="/library/Show"${rows}><td class="folder-name">Show</td></tr>
        </tbody></table></div>`;
}

afterEach(() => {
    delete document.body.dataset.libraryReadOnly;
    document.body.innerHTML = '';
    appState.taskDefinitions = [];
    appState.pinnedTaskKeys = [];
    localStorage.clear();
});

describe('the file context menu while the install is read only', () => {
    it('disables every item that would change the file, with the general sentence', () => {
        table({install: '1'});

        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(disabledReason('rename')).toBe(GLOBAL);
        expect(disabledReason('move')).toBe(GLOBAL);
        expect(disabledReason('edit-tracks')).toBe(GLOBAL);
        expect(disabledReason('release-info')).toBe(GLOBAL);
        expect(disabledReason('trash')).toBe(GLOBAL);
        expect(disabledReason('copy-to')).toBe(GLOBAL);
    });

    /** The menu ends with the way to the switch that turned those items off. */
    it('ends with a link to the Library Access switch', () => {
        table({install: '1'});

        showContextMenu(20, 20, [7], 'Episode.mkv');

        const links = document.querySelectorAll('a.menu-item[href="/settings/general?setting=library_read_only#safety"]');
        expect(links).toHaveLength(1);
        expect(links[0].nextElementSibling).toBeNull();
        expect(links[0].previousElementSibling?.classList.contains('menu-sep')).toBe(true);
    });

    /** Step 1 of Edit Subtitles only looks, and the modal refuses its actions itself. */
    it('leaves Edit Subtitles open on a video', () => {
        table({install: '1', rows: ' data-file-category="video"'});

        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(disabledReason('edit-subtitles')).toBe('');
    });

    /** Reading a library is the whole proposition of the setting. */
    it('leaves reading the file alone', () => {
        table({install: '1'});

        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(disabledReason('preview')).toBe('');
        expect(disabledReason('copy-filename')).toBe('');
    });

    it('disables Rename Selected Files', () => {
        table({install: '1'});

        showContextMenu(20, 20, [7, 8], '2 files selected');

        expect(disabledReason('bulk-rename')).toBe(GLOBAL);
        expect(item('bulk-rename')?.textContent).toContain('Rename Selected Files');
    });
});

describe('the file context menu while one library is read only', () => {
    /** A library's own access is set on Settings, Libraries, so the menu offers no link. */
    it('offers no link to the general switch', () => {
        table({rows: ' data-read-only="1"'});

        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(document.querySelector('a.menu-item[href*="#safety"]')).toBeNull();
    });

    it('names the library rather than the setting', () => {
        table({rows: ' data-read-only="1"'});

        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(disabledReason('rename')).toBe(LIBRARY);
        expect(disabledReason('trash')).toBe(LIBRARY);
    });

    /**
     * A copy reads its source and writes somewhere else, and `FileTransfer` asks about the
     * destination alone for exactly this case. Disabling it here would take away a copy out
     * of an archive into a working library, which is what a read-only library is for.
     */
    it('leaves Copy to Folder live, because the destination is not this library', () => {
        table({rows: ' data-read-only="1"'});

        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(disabledReason('copy-to')).toBe('');
        expect(disabledReason('move')).toBe(LIBRARY);
    });

    it('leaves a writable library alone', () => {
        table({});

        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(disabledReason('rename')).toBe('');
        expect(disabledReason('trash')).toBe('');
    });

    /**
     * A library a write probe refused disables the same items and says something else, because
     * the fix is different. Read only is a choice with nothing to fix, and this is a share the
     * app really cannot write.
     */
    it('names the failed probe rather than a setting nobody chose', () => {
        table({rows: ' data-read-only="1" data-not-writable="1"'});

        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(disabledReason('rename')).toBe(NOT_WRITABLE);
        expect(disabledReason('trash')).toBe(NOT_WRITABLE);
        expect(disabledReason('copy-to')).toBe('');
    });
});

describe('the Run Task submenu', () => {
    it('disables a pinned writing task and leaves a pinned finder alone', () => {
        table({install: '1'});
        appState.taskDefinitions = [
            {key: '48523bc2', label: 'Remux', writes_files: true},
            {key: 'f1d0d0e5', label: 'Find duplicates', writes_files: false},
        ];
        appState.pinnedTaskKeys = ['48523bc2', 'f1d0d0e5'];

        showContextMenu(20, 20, [7], 'Episode.mkv');

        const pinned = Array.from(document.querySelectorAll('[data-action="run-pinned-task"]'));
        const remux = pinned.find((el) => el.getAttribute('data-task-key') === '48523bc2');
        const finder = pinned.find((el) => el.getAttribute('data-task-key') === 'f1d0d0e5');

        expect(remux?.classList.contains('is-disabled')).toBe(true);
        expect(remux?.getAttribute('data-tooltip')).toBe(GLOBAL);
        expect(finder?.classList.contains('is-disabled')).toBe(false);
    });

    /** The picker disables its own writing tiles, and a scan writes nothing. */
    it('leaves Choose Task and Scan & Update Folder live', () => {
        table({install: '1'});

        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(disabledReason('run-task')).toBe('');
        expect(disabledReason('scan-files')).toBe('');
    });
});

describe('the folder context menu', () => {
    it('disables the folder operations that write, with the library sentence', () => {
        table({rows: ' data-read-only="1"'});

        showFolderContextMenu(20, 20, '/library/Show', 'Show');

        expect(disabledReason('folder-rename')).toBe(LIBRARY);
        expect(disabledReason('folder-move')).toBe(LIBRARY);
        expect(disabledReason('folder-bulk-rename')).toBe(LIBRARY);
        expect(disabledReason('folder-trash')).toBe(LIBRARY);
        expect(disabledReason('folder-copy')).toBe('');
    });

    it('leaves opening and copying the path alone', () => {
        table({install: '1'});

        showFolderContextMenu(20, 20, '/library/Show', 'Show');

        expect(disabledReason('folder-open')).toBe('');
        expect(disabledReason('copy-folderpath')).toBe('');
    });
});

describe('the mixed context menu', () => {
    it('refuses the whole selection when one of its rows is refused', () => {
        table({});
        const row = document.querySelector('tr.folder-row');
        row?.setAttribute('data-read-only', '1');
        row?.setAttribute('data-title-scope', '1');

        showMixedContextMenu(
            20,
            20,
            [{type: 'file', id: 7, path: '/library/Shows/Episode.mkv'}, {type: 'folder', path: '/library/Show', name: 'Show'}],
            [{id: 7, path: '/library/Shows/Episode.mkv'}],
            [{path: '/library/Show'}],
        );

        expect(disabledReason('move-mixed')).toBe(LIBRARY);
        expect(disabledReason('trash-mixed')).toBe(LIBRARY);
        expect(disabledReason('copy-mixed')).toBe('');
        expect(disabledReason('edit-mixed-tracks')).toBe(LIBRARY);
        expect(disabledReason('mixed-release-info')).toBe(LIBRARY);
        expect(disabledReason('edit-mixed-subtitles')).toBe('');
    });
});
