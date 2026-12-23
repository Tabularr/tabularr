/**
 * Tests for context-menus.js. Pure path-manipulation utilities.
 *
 * Mirrors: web/assets/js/app/context-menus.js
 */

import { describe, it, expect, vi, beforeAll, beforeEach, afterEach } from 'vitest';

vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));

// Only the two launchers are replaced: `setFilePickerContext` and
// `setFolderPickerContext` are module-private, so the way to reach them is the action
// that calls them, and opening the real picker would be a second module's behavior
// riding along in this file's assertions. Everything else task-picker exports stays
// real, because showContextMenu() builds its Run-task submenu from it.
vi.mock('app/copy-rows', () => ({copyRows: vi.fn(() => Promise.resolve(true))}));
vi.mock('app/drop-import', async (importOriginal) => ({
    ...(await importOriginal()),
    importFromPicker: vi.fn(() => Promise.resolve()),
}));
vi.mock('app/history-modal', async (importOriginal) => ({
    ...(await importOriginal()),
    openHistoryModal: vi.fn(),
}));
vi.mock('app/file-upload', async (importOriginal) => ({
    ...(await importOriginal()),
    openUploadDialog: vi.fn(),
}));
/** @type {Array<(grid: any) => void>} */
const gridBinders = [];
vi.mock('app/media-grid', async (importOriginal) => ({
    ...(await importOriginal()),
    getMediaGrid: vi.fn(() => null),
    onMediaGrid: (bind) => {
        gridBinders.push(bind);
        return () => {};
    },
}));
vi.mock('app/grid-folders', async (importOriginal) => ({
    ...(await importOriginal()),
    collapseAllFolders: vi.fn(() => Promise.resolve(true)),
    expandAllFolders: vi.fn(() => true),
}));
vi.mock('app/task-picker', async (importOriginal) => ({
    ...(await importOriginal()),
    openTaskPicker: vi.fn(),
    launchPinnedTask: vi.fn(),
}));
// Left as the real module (rows stay unloaded, so every extension resolves to Preview)
// except where a test overrides one call to exercise a different Default Apps choice.
vi.mock('app/opening-rules', async (importOriginal) => {
    const actual = await importOriginal();
    return {
        ...actual,
        resolveOpenAction: vi.fn(actual.resolveOpenAction),
        knownUserAppNames: vi.fn(actual.knownUserAppNames),
    };
});
import {
    getDirectoryFromPath,
    parseDirectoryParts,
    getCommonAncestorDirectory,
    buildSelectionPathPrefill,
    buildPathSelectionParams,
    showContextMenu,
    showFolderContextMenu,
    showMixedContextMenu,
    wireCtxDialogHtmxEvents,
    wireContextMenuEvents,
    clientMounts,
    hasClientMounts,
    toClientPath,
    copyContextValues,
    copyUnifiedValues,
    copyRowAsJson,
    copyTextToClipboardSimple,
    executeModalDismissAction,
    getFilenameFromRow,
    getMediaRowById,
    openMediaPathInNewTab,
    dropFilesFromSelection,
    dropFolderFromSelection,
    handleContextMenuAction,
    handleFolderContextMenuAction,
    wireBackdropDismiss,
    wireDeclarativeModalBackdropDismiss,
    dismissCtxDialog,
    dismissContextMenu,
    presentContextMenu,
    setCtxDialogDismissGuard,
    openSubtitleManager,
} from 'app/context-menus';
import {dialogAddress} from './support/dialog-request.js';
import {installDesktopShell, resetDesktopShellForTests} from 'app/desktop-shell';
import {knownUserAppNames, resetOpeningRulesForTests, resolveOpenAction} from 'app/opening-rules';
import {copyRows} from 'app/copy-rows';
import {openHistoryModal} from 'app/history-modal';
import {importFromPicker} from 'app/drop-import';
import {openUploadDialog} from 'app/file-upload';
import {getMediaGrid} from 'app/media-grid';
import {getSelectionPayload, selectFolder, setSelectionView} from 'app/selection-model';
import {appState} from 'app/state';
import {toast} from 'app/toast';
import {initMetadataMatches} from 'app/metadata-matches';

describe('folder bulk rename dialog', () => {
    it('opens the confirmed folder selection with a short, checked URL', async () => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"></div>';
        const previousHtmx = window.htmx;
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue({ok: true, status: 200,
            json: async () => ({ok: true, count: 2, confirm: false, selection_hash: 'a'.repeat(64)}),
        });
        window.htmx = {ajax: vi.fn().mockResolvedValue(null)};
        try {
            handleFolderContextMenuAction('folder-bulk-rename', '/library/Show', 'Show', ['/library/Show']);
            await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledOnce());

            const url = new URL(dialogAddress(window.htmx.ajax.mock.calls[0]), 'http://localhost');
            expect(url.pathname).toBe('/partials/ctx-dialog/bulk-rename');
            expect(url.searchParams.get('folder_path')).toBe('/library/Show');
            expect(url.searchParams.get('selection_hash')).toBe('a'.repeat(64));
            expect(url.searchParams.has('file_ids[]')).toBe(false);
            expect(url.toString().length).toBeLessThan(200);
        } finally {
            fetchSpy.mockRestore();
            window.htmx = previousHtmx;
        }
    });

    // The Actions status sits in the selection panel, which a folder's own menu need not open.
    it('says in a toast that a folder with no library file has nothing to rename, and opens nothing', async () => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"></div>';
        const previousHtmx = window.htmx;
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue({ok: true, status: 200,
            json: async () => ({ok: true, count: 0, confirm: false, selection_hash: 'a'.repeat(64)}),
        });
        const info = vi.spyOn(toast, 'info').mockImplementation(() => undefined);
        window.htmx = {ajax: vi.fn().mockResolvedValue(null)};
        try {
            handleFolderContextMenuAction('folder-bulk-rename', '/library/Show/Extras', 'Extras', ['/library/Show/Extras']);
            await vi.waitFor(() => expect(info).toHaveBeenCalledWith('The library holds no file in this folder, so there is nothing to rename.'));
            expect(window.htmx.ajax).not.toHaveBeenCalled();
        } finally {
            fetchSpy.mockRestore();
            info.mockRestore();
            window.htmx = previousHtmx;
        }
    });
});

// getDirectoryFromPath

describe('getDirectoryFromPath()', () => {
    it('returns directory for Unix path', () => {
        expect(getDirectoryFromPath('/home/user/file.txt')).toBe('/home/user');
    });

    it('returns directory for Windows path', () => {
        expect(getDirectoryFromPath('C:\\Users\\file.txt')).toBe('C:\\Users');
    });

    it('returns empty string for empty input', () => {
        expect(getDirectoryFromPath('')).toBe('');
    });

    it('returns empty string for filename only', () => {
        expect(getDirectoryFromPath('file.txt')).toBe('');
    });

    it('returns root for root-level file on Unix', () => {
        expect(getDirectoryFromPath('/file.txt')).toBe('/');
    });

    it('returns root for root-level file on Windows', () => {
        expect(getDirectoryFromPath('C:\\file.txt')).toBe('C:');
    });

    it('handles mixed separators (Windows path with trailing)', () => {
        expect(getDirectoryFromPath('D:\\data\\movies\\')).toBe('D:\\data\\movies');
    });

    it('trims whitespace', () => {
        expect(getDirectoryFromPath('  /a/b  ')).toBe('/a');
    });
});

// parseDirectoryParts

describe('parseDirectoryParts()', () => {
    it('returns default for empty input', () => {
        const result = parseDirectoryParts('');
        expect(result.root).toBe('');
        expect(result.rootKey).toBe('');
        expect(result.segments).toEqual([]);
    });

    it('parses Unix absolute path', () => {
        const result = parseDirectoryParts('/home/user/docs');
        expect(result.root).toBe('/');
        expect(result.rootKey).toBe('/');
        expect(result.sep).toBe('/');
        expect(result.segments).toEqual(['home', 'user', 'docs']);
    });

    it('parses Windows absolute path', () => {
        const result = parseDirectoryParts('C:\\Users\\Admin');
        expect(result.root).toBe('C:\\');
        expect(result.rootKey).toBe('c:\\');
        expect(result.sep).toBe('\\');
        expect(result.segments).toEqual(['Users', 'Admin']);
    });

    it('parses UNC path', () => {
        const result = parseDirectoryParts('\\\\server\\share\\folder');
        expect(result.root).toBe('\\\\');
        expect(result.rootKey).toBe('\\\\');
        expect(result.sep).toBe('\\');
        expect(result.segments).toEqual(['server', 'share', 'folder']);
    });

    it('parses relative path (no root)', () => {
        const result = parseDirectoryParts('a/b/c');
        expect(result.root).toBe('');
        expect(result.rootKey).toBe('');
        expect(result.sep).toBe('/');
        expect(result.segments).toEqual(['a', 'b', 'c']);
    });

    it('handles mixed separators (prefers backslash)', () => {
        const result = parseDirectoryParts('a\\b/c');
        expect(result.sep).toBe('\\');
        expect(result.segments).toEqual(['a', 'b', 'c']);
    });

    it('handles multiple consecutive separators', () => {
        const result = parseDirectoryParts('//a//b//');
        expect(result.root).toBe('/');
        expect(result.segments).toEqual(['a', 'b']);
    });

    it('handles Windows path with lowercase drive letter', () => {
        const result = parseDirectoryParts('d:\\data');
        expect(result.root).toBe('d:\\');
        expect(result.rootKey).toBe('d:\\');
    });

    it('filters empty segments from trailing slashes', () => {
        const result = parseDirectoryParts('/a/b/');
        expect(result.segments).toEqual(['a', 'b']);
    });
});

// getCommonAncestorDirectory

describe('getCommonAncestorDirectory()', () => {
    it('returns empty for empty array', () => {
        expect(getCommonAncestorDirectory([])).toBe('');
    });

    it('returns the single directory when only one', () => {
        expect(getCommonAncestorDirectory(['/home/user/docs'])).toBe('/home/user/docs');
    });

    it('finds common Unix ancestor', () => {
        const result = getCommonAncestorDirectory([
            '/home/user/docs/a',
            '/home/user/docs/b',
            '/home/user/docs/c/d',
        ]);
        expect(result).toBe('/home/user/docs');
    });

    it('finds common Windows ancestor', () => {
        const result = getCommonAncestorDirectory([
            'C:\\Users\\Admin\\docs\\a',
            'C:\\Users\\Admin\\docs\\b',
        ]);
        expect(result).toBe('C:\\Users\\Admin\\docs');
    });

    it('keeps a backslash in a Linux folder name', () => {
        const result = getCommonAncestorDirectory([
            '/srv/tv/Back\\Slash Show/Season 01',
            '/srv/tv/Back\\Slash Show/Season 02',
        ]);
        expect(result).toBe('/srv/tv/Back\\Slash Show');
    });

    it('returns empty when roots differ', () => {
        const result = getCommonAncestorDirectory([
            'C:\\data\\a',
            'D:\\data\\b',
        ]);
        expect(result).toBe('');
    });

    it('returns empty when Unix root differs from no-root', () => {
        const result = getCommonAncestorDirectory([
            '/a/b',
            'relative/path',
        ]);
        expect(result).toBe('');
    });

    it('returns root only when only root is shared', () => {
        const result = getCommonAncestorDirectory([
            '/a',
            '/b',
        ]);
        expect(result).toBe('/');
    });

    it('handles paths with trailing separators', () => {
        const result = getCommonAncestorDirectory([
            '/a/b/',
            '/a/b',
        ]);
        expect(result).toBe('/a/b');
    });

    it('filters out empty strings from input', () => {
        const result = getCommonAncestorDirectory(['', '/a/b/c', '']);
        expect(result).toBe('/a/b/c');
    });

    it('respects case-insensitive root matching on Windows', () => {
        const result = getCommonAncestorDirectory([
            'C:\\Users\\a',
            'c:\\Users\\b',
        ]);
        expect(result).toBe('C:\\Users');
    });
});

// buildSelectionPathPrefill / buildPathSelectionParams
//
// Regression coverage for the bug where a FOLDER right-click did not prefill
// the move/copy destination input with the folder's "current path". The
// prefill must now be derived for files-only, folders-only, and mixed
// selections alike.

describe('buildSelectionPathPrefill()', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    /** @param {[string, string][]} rows id -> full file path */
    const seedRows = (rows) => {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + rows.map(([id, path]) =>
                `<tr class="media-row" data-row-id="${id}" data-file-path="${path}"></tr>`,
            ).join('')
            + '</tbody></table></div>';
    };

    it('prefills with the directory of a single selected file', () => {
        seedRows([['1', '/library/Movies/Inception.mkv']]);
        const result = buildSelectionPathPrefill([1], []);
        expect(result.prefillPath).toBe('/library/Movies');
        expect(result.noteText).toBe('1 file selected.');
    });

    it('prefills with the common ancestor of multiple files', () => {
        seedRows([
            ['1', '/library/Movies/A/x.mkv'],
            ['2', '/library/Movies/B/y.mkv'],
        ]);
        const result = buildSelectionPathPrefill([1, 2], []);
        expect(result.prefillPath).toBe('/library/Movies');
        expect(result.noteText).toBe('2 files selected. They are in 2 folders.');
    });

    it('prefills with the PARENT directory for a single folder (the bug)', () => {
        const result = buildSelectionPathPrefill([], ['/library/Movies/Action']);
        expect(result.prefillPath).toBe('/library/Movies');
        expect(result.noteText).toBe('1 folder selected.');
    });

    it('prefills with the common ancestor of multiple folders', () => {
        const result = buildSelectionPathPrefill([], [
            '/library/Movies/Action',
            '/library/Shows/Comedy',
        ]);
        // Parents are /library/Movies and /library/Shows (2 distinct dirs).
        expect(result.prefillPath).toBe('/library');
        expect(result.noteText).toBe('2 folders selected. They are in 2 folders.');
    });

    it('omits the spread note when multiple folders share one parent', () => {
        const result = buildSelectionPathPrefill([], [
            '/library/Movies/Action',
            '/library/Movies/Comedy',
        ]);
        // Both parents collapse to /library/Movies (1 unique dir).
        expect(result.prefillPath).toBe('/library/Movies');
        expect(result.noteText).toBe('2 folders selected.');
    });

    it('prefills with the common ancestor of a mixed files+folders selection', () => {
        seedRows([['1', '/library/Movies/matrix.mkv']]);
        const result = buildSelectionPathPrefill([1], ['/library/Movies/Action']);
        // File dir and folder parent both resolve to /library/Movies.
        expect(result.prefillPath).toBe('/library/Movies');
        expect(result.noteText).toBe('1 file and 1 folder selected.');
    });

    it('returns an empty prefill when nothing is selected', () => {
        const result = buildSelectionPathPrefill([], []);
        expect(result.prefillPath).toBe('');
        expect(result.noteText).toBe('');
    });
});

describe('buildPathSelectionParams()', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('includes prefill_path + note_text for a files-only selection', () => {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="5" data-file-path="/lib/Shows/A/ep.mkv"></tr>'
            + '</tbody></table></div>';
        const params = buildPathSelectionParams([5], []);
        expect(params.get('file_ids[]')).toBe('5');
        expect(params.get('folder_paths[]')).toBeNull();
        expect(params.get('prefill_path')).toBe('/lib/Shows/A');
        expect(params.get('note_text')).toBe('1 file selected.');
    });

    it('includes prefill_path + note_text for a FOLDERS-ONLY selection (regression)', () => {
        const params = buildPathSelectionParams([], ['/lib/Shows/B']);
        expect(params.get('file_ids[]')).toBeNull();
        expect(params.get('folder_paths[]')).toBe('/lib/Shows/B');
        // Previously this was null. The destination input rendered empty.
        expect(params.get('prefill_path')).toBe('/lib/Shows');
        expect(params.get('note_text')).toBe('1 folder selected.');
    });

    it('includes prefill_path + note_text for a mixed selection', () => {
        document.body.innerHTML =
            '<div id="media-table-wrapper"><table><tbody>'
            + '<tr class="media-row" data-row-id="7" data-file-path="/lib/Shows/ep.mkv"></tr>'
            + '</tbody></table></div>';
        const params = buildPathSelectionParams([7], ['/lib/Shows/D']);
        // File at /lib/Shows and folder parent /lib/Shows -> common ancestor /lib/Shows.
        expect(params.getAll('file_ids[]')).toEqual(['7']);
        expect(params.getAll('folder_paths[]')).toEqual(['/lib/Shows/D']);
        expect(params.get('prefill_path')).toBe('/lib/Shows');
        expect(params.get('note_text')).toBe('1 file and 1 folder selected.');
    });
});

describe('the "Open" item offered by the row context menu', () => {
    /**
     * Builds a single-row media table and returns whether the menu offered "Open".
     *
     * @param {string} filePath
     * @returns {boolean}
     */
    function menuOffersOpenFor(filePath) {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="${filePath}"></tr>
            </tbody></table></div>`;
        try {
            showContextMenu(20, 20, [7], filePath);
            return document.querySelector('[data-action="preview"]') !== null;
        } finally {
            document.body.innerHTML = '';
        }
    }

    /**
     * The regression. This menu used to gate on a hand-written copy of the preview
     * extension list kept in task-picker.js, and that copy contained no audio format at
     * all. So the entire music library had no "Open" item, while double-clicking the
     * same row played it fine (the dblclick path never consulted the list). The gate now
     * comes from isPreviewableExtension(), which is derived from the modal's own dispatch
     * table, so the two routes cannot disagree again.
     */
    it.each(['mp3', 'flac', 'm4a', 'opus', 'wav'])('offers Open for a .%s file', (ext) => {
        expect(menuOffersOpenFor(`/library/Music/Track.${ext}`)).toBe(true);
    });

    it.each(['mkv', 'mp4', 'srt', 'jpg', 'nfo'])('still offers Open for a .%s file', (ext) => {
        expect(menuOffersOpenFor(`/library/Shows/Episode.${ext}`)).toBe(true);
    });

    /**
     * The negative case matters as much: offering "Open" for something the modal drops to
     * its download fallback is the dead control this gate exists to prevent.
     */
    it.each(['zip', 'iso', 'exe', 'vob'])('does not offer Open for a .%s file', (ext) => {
        expect(menuOffersOpenFor(`/library/Other/Blob.${ext}`)).toBe(false);
    });

    it('offers nothing to open when the row has no extension at all', () => {
        expect(menuOffersOpenFor('/library/Other/README')).toBe(false);
    });
});

describe('media context-menu navigation', () => {
    it('opens a single file path in a new browser tab', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv" data-file-category="video"></tr>
            </tbody></table></div>`;
        const previousOpen = window.open;
        window.open = vi.fn();

        try {
            showContextMenu(20, 20, [7], 'Episode.mkv');
            const item = document.querySelector('[data-action="open-new-tab"]');
            expect(item).not.toBeNull();
            // Open With has one child in a browser, so it collapses to a plain row.
            expect(item.closest('.ctx-submenu')).toBeNull();
            expect(document.querySelector('[data-action="preview"]')?.classList.contains('ctx-submenu-parent')).toBe(false);
            item.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(window.open).toHaveBeenCalledTimes(1);
            const [url, target, features] = window.open.mock.calls[0];
            const params = new URL(url, 'http://localhost').searchParams;
            // A new tab is a jump to the path, which keeps the preset by default. The server
            // gives way on a remembered library that does not hold the path.
            expect(params.get('path')).toBe('/library/Shows/Episode.mkv');
            expect(params.has('filter_preset_id')).toBe(false);
            expect(params.has('library_ids')).toBe(false);
            expect(target).toBe('_blank');
            expect(features).toBe('noopener');
        } finally {
            window.open = previousOpen;
            document.body.innerHTML = '';
        }
    });

    it('puts viewers under View and does not keep Bulk Rename for a single file', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv" data-file-category="video"></tr>
            </tbody></table></div>`;

        try {
            showContextMenu(20, 20, [7], 'Episode.mkv');
            const history = document.querySelector('[data-action="history"]');
            expect(history?.closest('.ctx-submenu')).not.toBeNull();
            expect(history?.textContent).toContain('History');
            expect(document.querySelector('[data-action="viewer-mediainfo"]')?.closest('.ctx-submenu')).not.toBeNull();
            expect(document.querySelector('[data-action="rename"]')?.classList.contains('ctx-submenu-parent')).toBe(false);
            expect(document.querySelector('[data-action="bulk-rename"]')).toBeNull();
            expect(document.querySelector('[data-action="trash"]')?.closest('.ctx-submenu')).toBeNull();
            expect(document.querySelector('[data-action="scan-files"]')?.closest('.ctx-submenu')).not.toBeNull();
            expect(document.querySelector('[data-action="run-task"]')?.textContent).toContain('Choose Task');
        } finally {
            document.body.innerHTML = '';
        }
    });

    /**
     * The right-click menu no longer carries it. Title tags are edited from the media
     * detail panel's title strip, which is per title, and the file selection the row
     * menu works on is not the unit a tag applies to.
     */
    it('does not offer the bulk tag dialog on a file selection', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/One.mkv"></tr>
                <tr class="media-row" data-row-id="9" data-file-path="/library/Shows/Two.mkv"></tr>
            </tbody></table></div>`;

        try {
            showContextMenu(20, 20, [7, 9], 'One.mkv');

            expect(document.querySelector('[data-action="edit-title-tags"]')).toBeNull();
        } finally {
            document.body.innerHTML = '';
        }
    });
});

/**
 * Top-level command/submenu labels of the open menu, skipping separators.
 *
 * @returns {string[]}
 */
function topLevelMenuLabels() {
    const menu = document.querySelector('.ctx-menu');
    if (!menu) {
        return [];
    }
    return [...menu.children]
        .filter((el) => el.classList.contains('menu-item'))
        .map((el) => {
            const clone = el.cloneNode(true);
            clone.querySelectorAll('.ctx-submenu, .menu-item-arrow').forEach((node) => node.remove());
            return clone.textContent.replace(/\s+/g, ' ').trim();
        });
}

/**
 * The rows of a top-level submenu, by its parent's label: a separator reads "--" and a
 * heading "# " and its text.
 *
 * @param {string} parentLabel
 * @returns {string[]}
 */
function submenuRows(parentLabel) {
    const parent = Array.from(document.querySelectorAll('.ctx-menu > .ctx-submenu-parent'))
        .find((node) => node.firstChild?.nextSibling?.textContent?.trim() === parentLabel || node.textContent.trim().startsWith(parentLabel));
    // The title slot stands in for the title groups until the menu's titles are read.
    return Array.from(parent.querySelector('.ctx-submenu').children).filter((node) => !node.hasAttribute('data-title-slot')).map((node) => {
        if (node.classList.contains('menu-sep')) {
            return '--';
        }
        const text = (node.querySelector('.menu-item-label')?.textContent ?? node.textContent).trim();
        return node.classList.contains('menu-heading') ? `# ${text}` : text;
    });
}

/** @returns {void} */
function assertNoSplitRows() {
    document.querySelectorAll('[data-action]').forEach((el) => {
        expect(el.querySelector(':scope > .ctx-submenu')).toBeNull();
    });
}

/**
 * Move to Trash is the last `[data-action]` and sits after a separator.
 *
 * @param {string} action
 * @returns {void}
 */
function assertTrashLast(action) {
    const items = [...document.querySelectorAll('.ctx-menu [data-action]')];
    expect(items.at(-1)?.getAttribute('data-action')).toBe(action);
    const trash = document.querySelector(`[data-action="${action}"]`);
    expect(trash?.previousElementSibling?.classList.contains('menu-sep')).toBe(true);
    // Red marks every destructive action, so a move to the trash is red though it comes back.
    expect(trash?.classList.contains('menu-item--danger')).toBe(true);
    expect(trash?.classList.contains('menu-item--warning')).toBe(false);
}

/** A stand-in for `window.__TAURI__` so `isDesktopShell()` is true. */
function fakeTauri() {
    const listeners = new Map();
    return {
        listeners,
        core: {invoke: () => Promise.resolve(null)},
        event: {
            listen: (name, handler) => {
                listeners.set(name, handler);
                return Promise.resolve(() => {});
            },
        },
    };
}

describe('context menu shape', () => {
    afterEach(() => {
        resetDesktopShellForTests();
        resetOpeningRulesForTests();
        document.documentElement.className = '';
        document.body.innerHTML = '';
    });

    it('never puts an action and a submenu on the same row', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv" data-file-category="video"></tr>
                <tr class="media-row" data-row-id="8" data-file-path="/library/Shows/Other.mkv"></tr>
                <tr class="folder-row" data-path="/library/Show" data-title-scope="1"><td class="folder-name">Show</td></tr>
                <tr class="folder-row" data-path="/library/Other"><td class="folder-name">Other</td></tr>
            </tbody></table></div>`;

        showContextMenu(20, 20, [7], 'Episode.mkv');
        assertNoSplitRows();

        showContextMenu(20, 20, [7, 8], '2 files selected');
        assertNoSplitRows();

        showFolderContextMenu(20, 20, '/library/Show', 'Show');
        assertNoSplitRows();

        showFolderContextMenu(20, 20, '/library/Show', 'Show', ['/library/Show', '/library/Other']);
        assertNoSplitRows();

        showMixedContextMenu(
            20,
            20,
            [{type: 'file', id: 7, path: '/library/Shows/Episode.mkv'}, {type: 'folder', path: '/library/Show', name: 'Show'}],
            [{id: 7, path: '/library/Shows/Episode.mkv'}],
            [{path: '/library/Show'}],
        );
        assertNoSplitRows();
    });

    it('opens each mixed Edit dialog with the selected files and folders', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-category="video" data-file-path="/library/Other/Episode.mkv"></tr>
                <tr class="folder-row" data-path="/library/Show" data-title-scope="1"></tr>
            </tbody></table></div>`;
        const previousHtmx = window.htmx;
        window.htmx = {ajax: vi.fn()};
        const unified = [
            {type: 'file', id: 7, path: '/library/Other/Episode.mkv'},
            {type: 'folder', path: '/library/Show'},
        ];

        try {
            for (const [action, pathname] of [
                ['edit-mixed-tracks', '/partials/ctx-dialog/edit-tracks'],
                ['edit-mixed-subtitles', '/partials/subtitles'],
                ['mixed-release-info', '/partials/ctx-dialog/release-info'],
            ]) {
                showMixedContextMenu(20, 20, unified, [unified[0]], [unified[1]]);
                const item = document.querySelector(`[data-action="${action}"]`);
                expect(item?.classList.contains('is-disabled')).toBe(false);
                item.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
                const url = new URL(dialogAddress(window.htmx.ajax.mock.lastCall), 'http://localhost');
                expect(url.pathname).toBe(pathname);
                expect(url.searchParams.getAll('file_ids[]')).toEqual(['7']);
                expect(url.searchParams.getAll('folder_paths[]')).toEqual(['/library/Show']);
            }
        } finally {
            window.htmx = previousHtmx;
        }
    });

    it('sends a selected subtitle file to mixed Edit Subtitles for server scope resolution', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="9" data-file-category="subtitle" data-file-path="/library/Other/Episode.en.srt"></tr>
                <tr class="folder-row" data-path="/library/Show" data-title-scope="1"></tr>
            </tbody></table></div>`;
        const previousHtmx = window.htmx;
        window.htmx = {ajax: vi.fn()};

        try {
            showMixedContextMenu(
                20, 20,
                [{type: 'file', id: 9, path: '/library/Other/Episode.en.srt'}, {type: 'folder', path: '/library/Show'}],
                [{id: 9, path: '/library/Other/Episode.en.srt'}],
                [{path: '/library/Show'}],
            );
            document.querySelector('[data-action="edit-mixed-subtitles"]')
                .dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            const url = new URL(dialogAddress(window.htmx.ajax.mock.lastCall), 'http://localhost');
            expect(url.searchParams.getAll('file_ids[]')).toEqual(['9']);
            expect(url.searchParams.getAll('folder_paths[]')).toEqual(['/library/Show']);
        } finally {
            window.htmx = previousHtmx;
        }
    });

    it('keeps Edit available when a selected title folder is outside the loaded rows', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Other/Episode.mkv"></tr>
            </tbody></table></div>`;

        showMixedContextMenu(
            20, 20,
            [{type: 'file', id: 7, path: '/library/Other/Episode.mkv'}, {type: 'folder', path: '/library/Show'}],
            [{id: 7, path: '/library/Other/Episode.mkv'}],
            [{path: '/library/Show'}],
        );

        expect(document.querySelector('[data-action="edit-mixed-tracks"]')?.classList.contains('is-disabled')).toBe(false);
    });

    it('says Open for a non-media file whose rule resolves to Default App', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="8" data-file-path="/library/Shows/notes.nfo" data-file-category="text"></tr>
            </tbody></table></div>`;

        installDesktopShell(fakeTauri());
        vi.mocked(resolveOpenAction).mockReturnValueOnce({type: 'default_app'});
        showContextMenu(20, 20, [8], 'notes.nfo');

        expect(topLevelMenuLabels()[0]).toBe('Open');
        expect(document.querySelector('[data-action="desktop-open"]')?.textContent).not.toContain('Desktop Player');
        expect(document.querySelector('[data-action="preview"]')?.textContent).toContain('Preview in App');
    });

    it('calls the operating system choice Default App when a non-media file\'s rule resolves to Preview', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="9" data-file-path="/library/Shows/notes.nfo" data-file-category="text"></tr>
            </tbody></table></div>`;

        installDesktopShell(fakeTauri());
        // No rule has loaded, so the real module's default for any extension is Preview.
        showContextMenu(20, 20, [9], 'notes.nfo');

        expect(topLevelMenuLabels()[0]).toBe('Open');
        expect(document.querySelector('[data-action="desktop-open"]')?.textContent).toContain('Default App');
        expect(document.querySelector('[data-action="desktop-open"]')?.textContent).not.toContain('Desktop Player');
    });

    it('matches the browser one-file menu of the redesign, row for row', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv"></tr>
            </tbody></table></div>`;

        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(topLevelMenuLabels()).toEqual([
            'Open',
            'Open in New Tab',
            'Run Task',
            'Edit',
            'View',
            'Copy',
            'File',
            'Move to Trash',
        ]);
        expect(submenuRows('File')).toEqual([
            'Download File', 'Upload Files Here…', '--', 'Move to Folder…', 'Copy to Folder…', 'Rename…',
        ]);
        expect(document.querySelector('[data-action="edit-tracks"]')?.textContent).toContain('Tracks');
        expect(document.querySelector('[data-action="edit-tracks"]')?.closest('.ctx-submenu')).not.toBeNull();
        expect(document.querySelector('[data-action="release-info"]')?.textContent).toContain('Release Info');
        expect(document.querySelector('[data-action="release-info"]')?.closest('.ctx-submenu')).not.toBeNull();
        assertTrashLast('trash');
        expect(document.querySelector('[data-action="desktop-open"]')).toBeNull();
        expect(document.querySelector('[data-action="desktop-reveal"]')).toBeNull();
        expect(document.querySelector('[data-action="desktop-open-with"]')).toBeNull();
        expect(document.querySelector('[data-action="folder-import-files"]')).toBeNull();
    });

    it('opens Release Info from the file Edit submenu', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv"></tr>
            </tbody></table></div>`;
        const previousHtmx = window.htmx;
        window.htmx = {ajax: vi.fn()};

        try {
            showContextMenu(20, 20, [7], 'Episode.mkv');
            const item = document.querySelector('[data-action="release-info"]');
            expect(item).not.toBeNull();
            item.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
            expect(String(dialogAddress(window.htmx.ajax.mock.calls[0]))).toContain('/partials/ctx-dialog/release-info');
            expect(String(dialogAddress(window.htmx.ajax.mock.calls[0]))).toContain('file_ids');
        } finally {
            window.htmx = previousHtmx;
            document.body.innerHTML = '';
        }
    });

    it('opens Edit Subtitles from the file Edit submenu, between Tracks and Release Info', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-category="video" data-file-path="/library/Shows/Episode.mkv"></tr>
                <tr class="media-row" data-row-id="8" data-file-category="audio" data-file-path="/library/Shows/Theme.mp3"></tr>
            </tbody></table></div>`;
        const previousHtmx = window.htmx;
        window.htmx = {ajax: vi.fn()};

        try {
            showContextMenu(20, 20, [7, 8], '2 files selected');
            const edit = [...document.querySelectorAll('.ctx-submenu [data-action^="edit-"], .ctx-submenu [data-action="release-info"]')].map((item) => item.dataset.action);
            expect(edit).toEqual(['edit-tracks', 'edit-subtitles', 'release-info']);
            const item = document.querySelector('[data-action="edit-subtitles"]');
            expect(item.classList.contains('is-disabled')).toBe(false);
            item.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
            expect(String(dialogAddress(window.htmx.ajax.mock.calls[0]))).toBe('/partials/subtitles?file_ids%5B%5D=7');
        } finally {
            window.htmx = previousHtmx;
            document.body.innerHTML = '';
        }
    });

    it('opens Edit Subtitles for a subtitle file in its containing folder', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="9" data-file-category="subtitle" data-file-path="/library/Shows/Season 01/Episode.en.srt"></tr>
            </tbody></table></div>`;
        const previousHtmx = window.htmx;
        window.htmx = {ajax: vi.fn()};

        try {
            showContextMenu(20, 20, [9], 'Episode.en.srt');
            const item = document.querySelector('[data-action="edit-subtitles"]');
            expect(item.classList.contains('is-disabled')).toBe(false);
            item.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
            expect(String(dialogAddress(window.htmx.ajax.mock.calls[0]))).toBe('/partials/subtitles?folder_path=%2Flibrary%2FShows%2FSeason+01&opened_ids%5B%5D=9');
        } finally {
            window.htmx = previousHtmx;
            document.body.innerHTML = '';
        }
    });

    it.each([
        ['several subtitle files', [9, 10], '?folder_path=%2Flibrary%2FShows%2FSeason+01&opened_ids%5B%5D=9&opened_ids%5B%5D=10'],
        ['a video and a subtitle file', [7, 10], '?file_ids%5B%5D=7&opened_ids%5B%5D=10'],
    ])('names the subtitle files Edit Subtitles opens on for %s', (_selection, ids, query) => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-category="video" data-file-path="/library/Shows/Season 01/Episode.mkv"></tr>
                <tr class="media-row" data-row-id="9" data-file-category="subtitle" data-file-path="/library/Shows/Season 01/Episode.en.srt"></tr>
                <tr class="media-row" data-row-id="10" data-file-category="subtitle" data-file-path="/library/Shows/Season 01/Episode.fr.srt"></tr>
            </tbody></table></div>`;
        const previousHtmx = window.htmx;
        window.htmx = {ajax: vi.fn()};

        try {
            openSubtitleManager(ids);

            expect(String(dialogAddress(window.htmx.ajax.mock.calls[0]))).toBe('/partials/subtitles' + query);
        } finally {
            window.htmx = previousHtmx;
            document.body.innerHTML = '';
        }
    });

    it('requires selected subtitle files to share a folder', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="9" data-file-category="subtitle" data-file-path="/library/Shows/Season 01/Episode.en.srt"></tr>
                <tr class="media-row" data-row-id="10" data-file-category="subtitle" data-file-path="/library/Shows/Season 01/Episode.fr.srt"></tr>
                <tr class="media-row" data-row-id="11" data-file-category="subtitle" data-file-path="/library/Shows/Season 02/Episode.en.srt"></tr>
            </tbody></table></div>`;

        showContextMenu(20, 20, [9, 10], '2 files selected');
        expect(document.querySelector('[data-action="edit-subtitles"]').classList.contains('is-disabled')).toBe(false);

        showContextMenu(20, 20, [9, 11], '2 files selected');
        const item = document.querySelector('[data-action="edit-subtitles"]');
        expect(item.classList.contains('is-disabled')).toBe(true);
        expect(item.getAttribute('data-tooltip')).toBe('Select subtitle files from one folder');
        document.body.innerHTML = '';
    });

    it('disables Edit Subtitles when no targeted row is a video or subtitle', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="8" data-file-category="audio" data-file-path="/library/Music/Theme.mp3"></tr>
            </tbody></table></div>`;

        showContextMenu(20, 20, [8], 'Theme.mp3');

        const item = document.querySelector('[data-action="edit-subtitles"]');
        expect(item.classList.contains('is-disabled')).toBe(true);
        expect(item.getAttribute('data-tooltip')).toBe('Select a video or subtitle file');
        document.body.innerHTML = '';
    });

    it('renames several files as "Rename Selected Files…"', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/A.mkv"></tr>
                <tr class="media-row" data-row-id="8" data-file-path="/library/B.mkv"></tr>
                <tr class="media-row" data-row-id="9" data-file-path="/library/C.mkv"></tr>
            </tbody></table></div>`;

        showContextMenu(20, 20, [7, 8, 9], '3 files selected');

        const rename = document.querySelector('[data-action="bulk-rename"]');
        expect(rename?.textContent).toContain('Rename Selected Files…');
        expect(document.querySelector('[data-action="rename"]')).toBeNull();
        expect(document.querySelector('[data-action="preview"]')).toBeNull();
        assertTrashLast('trash');
    });

    it('renames checked file IDs under a selected folder without expanding the folder', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Show/English.srt"></tr>
            </tbody></table></div>`;
        appState.selectedRowIds = new Set();
        appState.selectedFolderPaths = new Set();
        appState.selectedFileIdToPath = new Map();
        setSelectionView({
            fileRows: () => [{kind: 'file', id: 7, path: '/library/Show/English.srt'}],
            allRows: () => null,
            totalRows: () => 2,
            applied: () => {},
        });
        selectFolder('/library/Show');
        setSelectionView(null);
        expect([...appState.selectedRowIds]).toEqual([7]);
        expect(getSelectionPayload().files).toEqual([]);

        // A right-click on the grid reaches the menu through its contextmenu event.
        let gridContextMenu;
        gridBinders.length = 0;
        wireContextMenuEvents();
        gridBinders.forEach((bind) => bind({on: (type, handler) => {
            if (type === 'contextmenu') {
                gridContextMenu = handler;
            }
        }}));
        const contextMenuHandler = (/** @type {MouseEvent} */ event) => {
            const target = /** @type {HTMLElement} */ (event.target);
            const row = target.classList.contains('folder-row')
                ? {kind: 'folder', id: target.dataset.path}
                : {kind: 'file', id: Number(target.dataset.rowId)};
            gridContextMenu({row, columnKey: null, event, preventDefault: () => {}});
        };

        const previousHtmx = window.htmx;
        window.htmx = {ajax: vi.fn()};
        try {
            const event = new MouseEvent('contextmenu', {bubbles: true, cancelable: true});
            Object.defineProperty(event, 'target', {value: document.querySelector('.folder-row')});
            contextMenuHandler(event);
            const rename = document.querySelector('[data-action="bulk-rename-selected"]');
            expect(rename?.textContent).toContain('Rename Selected Files…');
            rename.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
            const url = new URL(dialogAddress(window.htmx.ajax.mock.calls[0]), 'http://localhost');
            expect(url.pathname).toBe('/partials/ctx-dialog/bulk-rename');
            expect(url.searchParams.getAll('file_ids[]')).toEqual(['7']);
            expect(url.searchParams.has('folder_path')).toBe(false);

            const fileEvent = new MouseEvent('contextmenu', {bubbles: true, cancelable: true});
            Object.defineProperty(fileEvent, 'target', {value: document.querySelector('.media-row')});
            contextMenuHandler(fileEvent);
            expect(document.querySelector('[data-action="bulk-rename-selected"]')?.textContent).toContain('Rename Selected Files…');

            document.querySelector('.folder-row').dataset.readOnly = '1';
            contextMenuHandler(event);
            expect(document.querySelector('[data-action="bulk-rename-selected"]')?.classList.contains('is-disabled')).toBe(false);

            document.querySelector('.media-row').dataset.deleted = '1';
            contextMenuHandler(event);
            const deletedRename = document.querySelector('[data-action="bulk-rename-selected"]');
            expect(deletedRename?.classList.contains('is-disabled')).toBe(true);
            expect(deletedRename?.getAttribute('data-tooltip')).toContain('selected files have been deleted');
        } finally {
            window.htmx = previousHtmx;
            appState.selectedRowIds.clear();
            appState.selectedFolderPaths.clear();
            appState.selectedFileIdToPath.clear();
        }
    });

    it('offers Expand All on one folder in Tree view alone', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><div class="virtual-table-shell" data-view="folder"><table><tbody>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
            </tbody></table></div></div>`;
        showFolderContextMenu(20, 20, '/library/Show', 'Show');
        expect(document.querySelector('[data-action="folder-expand-all"]')).toBeNull();

        document.querySelector('.virtual-table-shell')?.setAttribute('data-view', 'tree');
        showFolderContextMenu(20, 20, '/library/Show', 'Show');
        const item = document.querySelector('[data-action="folder-expand-all"]');
        expect(item?.textContent).toContain('Expand All');
        showFolderContextMenu(20, 20, '/library/Show', 'Show', ['/library/Show', '/library/Other']);
        expect(document.querySelector('[data-action="folder-expand-all"]')).toBeNull();
    });

    // The table options hold Expand All and Collapse All for Folder view, so a folder's menu
    // offers neither, for one folder or many.
    it('offers no Expand All Folders or Collapse All Folders in Folder view, for one folder or many', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><div class="virtual-table-shell" data-view="folder"><table><tbody>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
            </tbody></table></div></div>`;
        for (const paths of [undefined, ['/library/Show', '/library/Other']]) {
            showFolderContextMenu(20, 20, '/library/Show', 'Show', paths);
            expect(document.querySelector('[data-action="folders-expand-all"]')).toBeNull();
            expect(document.querySelector('[data-action="folders-collapse-all"]')).toBeNull();
            expect(document.querySelector('.ctx-menu')?.textContent).not.toContain('All Folders');
        }
    });

    it('keeps the one history of a folder above the titles as a plain row, and the rename pair', () => {
        document.body.innerHTML = `
            <table><tbody>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
            </tbody></table>`;

        showFolderContextMenu(20, 20, '/library/Show', 'Show');

        const history = document.querySelector('[data-action="folder-history"]');
        expect(history?.classList.contains('ctx-submenu-parent')).toBe(false);
        expect(history?.textContent).toContain('History');
        expect(document.querySelector('[data-action="folder-rename"]')?.textContent).toContain('Rename Folder…');
        expect(document.querySelector('[data-action="folder-bulk-rename"]')?.textContent).toContain('Rename Files Inside…');
        assertTrashLast('folder-trash');
        expect(document.querySelector('[data-action="folder-desktop-reveal"]')).toBeNull();
        expect(document.querySelector('[data-action="folder-import-files"]')).toBeNull();
    });

    it('puts Move to Trash last after a separator in every variant', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/A.mkv"></tr>
                <tr class="folder-row" data-path="/library/Show"></tr>
                <tr class="folder-row" data-path="/library/Other"></tr>
            </tbody></table></div>`;

        showContextMenu(20, 20, [7], 'A.mkv');
        assertTrashLast('trash');

        showFolderContextMenu(20, 20, '/library/Show', 'Show', ['/library/Show', '/library/Other']);
        assertTrashLast('folder-trash');
        expect(document.querySelector('[data-action="folder-rename"]')).toBeNull();

        showMixedContextMenu(
            20,
            20,
            [{type: 'file', id: 7, path: '/library/A.mkv'}, {type: 'folder', path: '/library/Show', name: 'Show'}],
            [{id: 7, path: '/library/A.mkv'}],
            [{path: '/library/Show'}],
        );
        assertTrashLast('trash-mixed');
        expect(document.querySelector('.ctx-menu-section-label')).toBeNull();
    });

    it('does nothing when a submenu parent label is clicked', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv"></tr>
            </tbody></table></div>`;

        showContextMenu(20, 20, [7], 'Episode.mkv');
        const parent = [...document.querySelectorAll('.ctx-submenu-parent')]
            .find((el) => el.textContent.includes('Run Task'));
        expect(parent).toBeTruthy();
        parent.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

        expect(document.querySelector('.ctx-menu')).not.toBeNull();
        expect(document.querySelector('[data-action="run-task"]')).not.toBeNull();
    });

    it('builds shell-only folder rows only inside the desktop shell', () => {
        document.body.innerHTML = `
            <table><tbody>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
            </tbody></table>`;

        installDesktopShell(fakeTauri());
        showFolderContextMenu(20, 20, '/library/Show', 'Show');

        expect(document.querySelector('[data-action="folder-desktop-reveal"]')).not.toBeNull();
        expect(submenuRows('File')).toEqual([
            'Import Files…', 'Import Folders…', '--', 'Move to Folder…', 'Copy to Folder…', 'Rename Folder…', 'Rename Files Inside…',
        ]);
        expect(document.querySelector('[data-action="folder-open-new-tab"]')?.textContent).toContain('Open in New Window');
        assertNoSplitRows();
    });

    it('puts Play in Desktop Player first in the shell when the rule resolves to Default App', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv" data-file-category="video"></tr>
            </tbody></table></div>`;

        installDesktopShell(fakeTauri());
        vi.mocked(resolveOpenAction).mockReturnValueOnce({type: 'default_app'});
        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(topLevelMenuLabels()[0]).toBe('Play in Desktop Player');
        expect(document.querySelector('[data-action="desktop-open"]')?.closest('.ctx-submenu')).toBeNull();
        expect(document.querySelector('[data-action="preview"]')?.closest('.ctx-submenu')).not.toBeNull();
        expect(document.querySelector('[data-action="preview"]')?.textContent).toContain('Preview in App');
        expect(document.querySelector('[data-action="desktop-open-with"]')?.closest('.ctx-submenu')).not.toBeNull();
        expect(document.querySelector('[data-action="open-new-tab"]')?.textContent).toContain('Open in New Window');
        assertNoSplitRows();
        assertTrashLast('trash');
    });

    it('puts Open first in the shell when the rule resolves to Preview, with Desktop Player under Open With', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv" data-file-category="video"></tr>
            </tbody></table></div>`;

        installDesktopShell(fakeTauri());
        // No rule has loaded, so the real module's default for any extension is Preview.
        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(topLevelMenuLabels()[0]).toBe('Open');
        expect(document.querySelector('[data-action="preview"]')?.closest('.ctx-submenu')).toBeNull();
        expect(document.querySelector('[data-action="desktop-open"]')?.closest('.ctx-submenu')).not.toBeNull();
        expect(document.querySelector('[data-action="desktop-open"]')?.textContent).toContain('Desktop Player');
        assertNoSplitRows();
    });

    it('offers each of this machine\'s named apps in Open With, and dispatches the clicked one', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv" data-file-category="video"></tr>
            </tbody></table></div>`;

        installDesktopShell(fakeTauri());
        vi.mocked(resolveOpenAction).mockReturnValueOnce({type: 'user_app', name: 'VLC'});
        vi.mocked(knownUserAppNames).mockReturnValueOnce(['VLC', 'MPV']);
        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(topLevelMenuLabels()[0]).toBe('Play in Desktop Player');
        const primary = document.querySelector('[data-action="desktop-user-app"][data-user-app="VLC"]');
        expect(primary?.closest('.ctx-submenu')).toBeNull();
        const alternative = document.querySelector('[data-action="desktop-user-app"][data-user-app="MPV"]');
        expect(alternative?.closest('.ctx-submenu')).not.toBeNull();
        expect(document.querySelectorAll('[data-action="desktop-user-app"][data-user-app="VLC"]')).toHaveLength(1);
    });

    it('says so on Open when the rule\'s app is not on this computer and its browser choice stands in', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv" data-file-category="video"></tr>
            </tbody></table></div>`;

        installDesktopShell(fakeTauri());
        vi.mocked(resolveOpenAction).mockReturnValueOnce({type: 'view', view: 'preview', missingApp: 'VLC'});
        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(topLevelMenuLabels()[0]).toBe('Open');
        const open = /** @type {HTMLElement} */ (document.querySelector('.menu-item[data-action="preview"][data-open-note]'));
        expect(open.closest('.ctx-submenu')).toBeNull();
        expect(open.getAttribute('data-open-note')).toBe(
            'VLC is not on this computer, so this file opened in Preview. Add it on Settings\u00A0→\u00A0Desktop →\u00A0Your\u00A0Apps.',
        );

        open.click();

        expect(document.body.textContent).toContain('VLC is not on this computer, so this file opened in Preview.');
    });

    it('offers the three OS rows to a loopback browser tab, without the shell-only swap', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv" data-file-category="video"></tr>
            </tbody></table></div>`;

        document.documentElement.classList.add('is-local-client');
        showContextMenu(20, 20, [7], 'Episode.mkv');

        expect(topLevelMenuLabels()[0]).toBe('Open');
        const openWith = document.querySelector('[data-action="desktop-open"]')?.closest('.ctx-submenu');
        expect(openWith).not.toBeNull();
        expect(document.querySelector('[data-action="desktop-open"]')?.textContent).toContain('Desktop Player');
        expect(document.querySelector('[data-action="desktop-open-with"]')?.closest('.ctx-submenu')).toBe(openWith);
        expect(document.querySelector('[data-action="open-new-tab"]')?.closest('.ctx-submenu')).toBe(openWith);
        expect(document.querySelector('[data-action="open-new-tab"]')?.textContent).toContain('Open in New Tab');
        expect(document.querySelector('[data-action="desktop-reveal"]')).not.toBeNull();
        expect(document.querySelector('[data-action="preview"]')?.textContent).not.toContain('Preview in App');
        expect(document.querySelector('[data-action="folder-import-files"]')).toBeNull();
        expect(document.querySelector('[data-action="folder-import-folders"]')).toBeNull();
        assertNoSplitRows();
    });

    it('offers folder Show in File Manager to a loopback tab, not the import rows', () => {
        document.body.innerHTML = `
            <table><tbody>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
            </tbody></table>`;

        document.documentElement.classList.add('is-local-client');
        showFolderContextMenu(20, 20, '/library/Show', 'Show');

        expect(document.querySelector('[data-action="folder-desktop-reveal"]')).not.toBeNull();
        expect(document.querySelector('[data-action="folder-import-files"]')).toBeNull();
        expect(document.querySelector('[data-action="folder-import-folders"]')).toBeNull();
        expect(document.querySelector('[data-action="folder-open-new-tab"]')?.textContent).toContain('Open in New Tab');
    });

    it('disables Choose Task on a mixed menu when only a file is deleted, not the scan', () => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/A.mkv" data-deleted="1"></tr>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
            </tbody></table></div>`;

        showMixedContextMenu(
            20,
            20,
            [{type: 'file', id: 7, path: '/library/A.mkv'}, {type: 'folder', path: '/library/Show', name: 'Show'}],
            [{id: 7, path: '/library/A.mkv'}],
            [{path: '/library/Show'}],
        );

        expect(document.querySelector('[data-action="run-task"]')?.classList.contains('is-disabled')).toBe(true);
        expect(document.querySelector('[data-action="scan-folders"]')?.classList.contains('is-disabled')).toBe(false);
        expect(document.querySelector('[data-action="scan-folders"]')?.textContent.trim()).toBe('Scan & Update Folder');
        expect(document.querySelector('[data-action="scan-folders-plain"]')?.textContent.trim()).toBe('Scan Folder');
    });

    it.each([
        ['one file', [7], 'Scan & Update Folder'],
        ['two files of one folder', [7, 8], 'Scan & Update Folder'],
        ['files of two folders', [7, 9], 'Scan & Update Folders'],
    ])('says a file is scanned with its folder, for %s', (name, ids, label) => {
        const plain = label.replace('Scan & Update', 'Scan');
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/A/1.mkv"></tr>
                <tr class="media-row" data-row-id="8" data-file-path="/library/A/2.mkv"></tr>
                <tr class="media-row" data-row-id="9" data-file-path="/library/B/3.mkv"></tr>
            </tbody></table></div>`;

        showContextMenu(20, 20, ids, '1.mkv');

        expect(document.querySelector('[data-action="scan-files"]')?.textContent.trim()).toBe(label);
        expect(document.querySelector('[data-action="scan-files-plain"]')?.textContent.trim()).toBe(plain);
        expect(submenuRows('Run Task').indexOf(plain)).toBe(submenuRows('Run Task').indexOf(label) - 1);
        document.body.innerHTML = '';
    });
});

/**
 * The Scan submenu holds the quick scan menu's entries, and an entry needs its connection to
 * cover the folder. It follows `window.mediaUiBootstrap.mediaServers`, the list layout.php
 * renders from the connection catalog, so a fourth media server type counts.
 */
describe('the Scan submenu', () => {
    const todaysServers = window.mediaUiBootstrap.mediaServers;
    const previousProviders = appState.availableProviders;

    /** @param {string} pathSources each library path's sources, as JSON */
    const renderFolder = (pathSources) => {
        document.body.innerHTML = `
            <div id="path-nav-bar" data-library-path-sources='${pathSources}'></div>
            <table><tbody>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
            </tbody></table>`;
    };

    afterEach(() => {
        window.mediaUiBootstrap.mediaServers = todaysServers;
        appState.availableProviders = previousProviders;
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });

    it('holds the three entries with a rule before the request to the connections', () => {
        renderFolder('{"/library": ["servarr", "plex"]}');
        appState.availableProviders = ['servarr', 'plex'];

        showFolderContextMenu(20, 20, '/library/Show', 'Show');

        expect(submenuRows('Scan')).toEqual(['Scan', 'Scan & Update', 'Deep Scan & Update', '--', 'Ask Connections to Rescan']);
        expect(submenuRows('Run Task')).not.toContain('Scan & Update');
    });

    it('holds Deep Scan & Update where no media server covers the folder', () => {
        renderFolder('{"/library": ["servarr"]}');
        appState.availableProviders = ['servarr', 'plex'];

        showFolderContextMenu(20, 20, '/library/Show', 'Show');

        expect(submenuRows('Scan')).toEqual(['Scan', 'Scan & Update', 'Deep Scan & Update', '--', 'Ask Connections to Rescan']);
    });

    it('holds the three scans alone where nothing covers the folder', () => {
        renderFolder('{"/library": []}');
        appState.availableProviders = ['servarr', 'plex'];

        showFolderContextMenu(20, 20, '/library/Show', 'Show');

        expect(submenuRows('Scan')).toEqual(['Scan', 'Scan & Update', 'Deep Scan & Update']);
    });

    it('runs a plain scan of every selected folder', async () => {
        renderFolder('{"/library": []}');
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(async () => new Response(
            JSON.stringify({ok: true, data: {queued: []}}), {status: 200},
        ));

        showFolderContextMenu(20, 20, '/library/Show', 'Show', ['/library/Show', '/library/Other']);
        document.querySelector('[data-action="folder-plain-scan"]')?.dispatchEvent(new MouseEvent('click', {bubbles: true}));

        await vi.waitFor(() => {
            const call = fetchSpy.mock.calls.find(([url]) => String(url) === '/ui/libraries/scan-folders');
            expect(JSON.parse(String(call?.[1]?.body))).toEqual({paths: ['/library/Show', '/library/Other'], scan_gates: 'scan'});
        });
    });

    it('counts a media server type the catalog adds', () => {
        renderFolder('{"/library": ["fakeserver"]}');
        window.mediaUiBootstrap.mediaServers = [...todaysServers, {type: 'fakeserver', label: 'FakeServer', icon: null}];
        appState.availableProviders = ['fakeserver'];

        showFolderContextMenu(20, 20, '/library/Show', 'Show');

        expect(submenuRows('Scan')).toContain('Ask Connections to Rescan');
    });

    it('asks about every selected folder, and the toast says who was asked', async () => {
        renderFolder('{"/library": ["servarr"]}');
        appState.availableProviders = ['servarr'];
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(async () => new Response(
            JSON.stringify({ok: true, message: 'Asking connections to rescan.', data: {}}), {status: 200},
        ));

        showFolderContextMenu(20, 20, '/library/Show', 'Show', ['/library/Show', '/library/Other']);
        document.querySelector('[data-action="folder-ask-connections"]')?.dispatchEvent(new MouseEvent('click', {bubbles: true}));

        await vi.waitFor(() => {
            const call = fetchSpy.mock.calls.find(([url]) => String(url) === '/ui/media/ask-connections-to-rescan');
            expect(JSON.parse(String(call?.[1]?.body))).toEqual({paths: ['/library/Show', '/library/Other']});
        });
        await vi.waitFor(() => expect(document.body.textContent).toContain('Asking connections to rescan.'));
    });
});

describe('folder context-menu actions', () => {
    it('opens a single folder path in a new browser tab', () => {
        document.body.innerHTML = '<table><tbody><tr class="folder-row" data-path="/library/Show"></tr></tbody></table>';
        const previousOpen = window.open;
        window.open = vi.fn();

        try {
            showFolderContextMenu(20, 20, '/library/Show', 'Show');
            const item = document.querySelector('[data-action="folder-open-new-tab"]');
            expect(item).not.toBeNull();
            item.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            const [url, target] = window.open.mock.calls[0];
            expect(new URL(url, 'http://localhost').searchParams.get('path')).toBe('/library/Show');
            expect(target).toBe('_blank');
        } finally {
            window.open = previousOpen;
            document.body.innerHTML = '';
        }
    });

    /** The folder menu never offered it, and the file menu no longer does either. */
    it('does not offer the bulk tag dialog on a folder', () => {
        document.body.innerHTML = '<table><tbody><tr class="folder-row" data-path="/library/Show"></tr></tbody></table>';

        try {
            showFolderContextMenu(20, 20, '/library/Show', 'Show');

            expect(document.querySelector('[data-action="edit-title-tags"]')).toBeNull();
        } finally {
            document.body.innerHTML = '';
        }
    });

    it('starts Edit Tracks before removing the menu', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <table><tbody><tr class="folder-row" data-path="/library/Show" data-title-scope="1">
                <td class="folder-name">Show</td>
            </tr></tbody></table>`;
        const previousHtmx = window.htmx;
        let menuWasPresentWhenRequested = false;
        window.htmx = {
            ajax: vi.fn(() => {
                menuWasPresentWhenRequested = document.querySelector('.ctx-menu') !== null;
            }),
        };

        try {
            showFolderContextMenu(20, 20, '/library/Show', 'Show');
            const item = document.querySelector('[data-action="folder-edit-tracks"]');
            expect(item).not.toBeNull();
            expect(item.closest('.ctx-submenu')).not.toBeNull();
            expect(document.querySelector('[data-action="folder-release-info"]')?.closest('.ctx-submenu')).not.toBeNull();
            item.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
            expect(String(dialogAddress(window.htmx.ajax.mock.calls[0]))).toContain('/partials/ctx-dialog/edit-tracks');
            expect(menuWasPresentWhenRequested).toBe(true);
        } finally {
            window.htmx = previousHtmx;
            document.body.innerHTML = '';
        }
    });

    it('opens Edit Subtitles on a title folder from the folder Edit submenu', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <table><tbody><tr class="folder-row" data-path="/library/Show" data-title-scope="1">
                <td class="folder-name">Show</td>
            </tr></tbody></table>`;
        const previousHtmx = window.htmx;
        window.htmx = {ajax: vi.fn()};

        try {
            showFolderContextMenu(20, 20, '/library/Show', 'Show');
            const item = document.querySelector('[data-action="folder-edit-subtitles"]');
            expect(item?.closest('.ctx-submenu')).not.toBeNull();
            item.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(String(dialogAddress(window.htmx.ajax.mock.calls[0]))).toBe('/partials/subtitles?folder_path=%2Flibrary%2FShow');
        } finally {
            window.htmx = previousHtmx;
            document.body.innerHTML = '';
        }
    });

    it('opens Release Info from the folder Edit submenu', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <table><tbody><tr class="folder-row" data-path="/library/Show" data-title-scope="1">
                <td class="folder-name">Show</td>
            </tr></tbody></table>`;
        const previousHtmx = window.htmx;
        window.htmx = {ajax: vi.fn()};

        try {
            showFolderContextMenu(20, 20, '/library/Show', 'Show');
            const item = document.querySelector('[data-action="folder-release-info"]');
            expect(item).not.toBeNull();
            item.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
            expect(String(dialogAddress(window.htmx.ajax.mock.calls[0]))).toContain('/partials/ctx-dialog/release-info');
        } finally {
            window.htmx = previousHtmx;
            document.body.innerHTML = '';
        }
    });

    it('moves the complete checked folder selection when one checked folder is right-clicked', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <table><tbody>
                <tr class="folder-row" data-path="/library/A"><td class="folder-name">A</td></tr>
                <tr class="folder-row" data-path="/library/B"><td class="folder-name">B</td></tr>
            </tbody></table>`;
        const previousHtmx = window.htmx;
        window.htmx = {ajax: vi.fn()};

        try {
            showFolderContextMenu(20, 20, '/library/A', 'A', ['/library/A', '/library/B']);
            expect(document.querySelector('[data-action="folder-rename"]')).toBeNull();
            const item = document.querySelector('[data-action="folder-move"]');
            item.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

            expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
            const requestUrl = dialogAddress(window.htmx.ajax.mock.calls[0]);
            const params = new URL(requestUrl, 'http://localhost').searchParams;
            expect(params.getAll('folder_paths[]')).toEqual(['/library/A', '/library/B']);
            expect(params.get('operation_mode')).toBe('folders');
        } finally {
            window.htmx = previousHtmx;
            document.body.innerHTML = '';
        }
    });

    describe('while a filter narrows the table', () => {
        /** @type {*} */
        let previousHtmx;

        /** @param {Record<string, unknown>} answer */
        const answering = (answer) => vi.fn(async () => ({ok: true, status: 200, json: async () => ({ok: true, ...answer})}));

        beforeEach(() => {
            document.body.innerHTML = `
                <div id="ctx-dialog-anchor"></div>
                <input type="hidden" id="filter-q" value="S01E01">
                <table><tbody><tr class="folder-row" data-path="/library/Show" data-title-scope="1">
                    <td class="folder-name">Show</td>
                </tr></tbody></table>`;
            previousHtmx = window.htmx;
            window.htmx = {ajax: vi.fn()};
        });

        afterEach(() => {
            window.htmx = previousHtmx;
            document.body.innerHTML = '';
            vi.unstubAllGlobals();
        });

        /** @param {string} action */
        const click = (action) => {
            showFolderContextMenu(20, 20, '/library/Show', 'Show');
            document.querySelector(`[data-action="${action}"]`).dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        };

        /** @returns {URLSearchParams} */
        const opened = () => new URL(String(dialogAddress(window.htmx.ajax.mock.calls[0])), 'http://localhost').searchParams;

        it.each([
            ['folder-edit-tracks', '/partials/ctx-dialog/edit-tracks'],
            ['folder-release-info', '/partials/ctx-dialog/release-info'],
            ['folder-edit-subtitles', '/partials/subtitles'],
        ])('opens %s on the files of the folder the table shows', async (action, url) => {
            const fetchMock = answering({narrows: true, ids: [11]});
            vi.stubGlobal('fetch', fetchMock);

            click(action);
            await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledTimes(1));

            expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({files: [], folders: ['/library/Show']});
            expect(String(dialogAddress(window.htmx.ajax.mock.calls[0]))).toContain(url + '?');
            expect(opened().getAll('file_ids[]')).toEqual(['11']);
            expect(opened().has('folder_path')).toBe(false);
        });

        it('moves the files of the folder the table shows, as files', async () => {
            vi.stubGlobal('fetch', answering({narrows: true, ids: [11, 12]}));

            click('folder-move');
            await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledTimes(1));

            expect(opened().getAll('file_ids[]')).toEqual(['11', '12']);
            expect(opened().getAll('folder_paths[]')).toEqual([]);
            expect(opened().get('operation_mode')).toBe('files');
        });

        it('renames the files of the folder the table shows', async () => {
            vi.stubGlobal('fetch', answering({narrows: true, ids: [11]}));

            click('folder-bulk-rename');
            await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledTimes(1));

            expect(String(dialogAddress(window.htmx.ajax.mock.calls[0]))).toContain('/partials/ctx-dialog/bulk-rename?');
            expect(opened().getAll('file_ids[]')).toEqual(['11']);
        });

        it('opens the whole folder when the server says nothing narrows it', async () => {
            vi.stubGlobal('fetch', answering({narrows: false, ids: []}));

            click('folder-edit-tracks');
            await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledTimes(1));

            expect(opened().getAll('folder_paths[]')).toEqual(['/library/Show']);
        });

        it('opens nothing when no file of the folder matches', async () => {
            const fetchMock = answering({narrows: true, ids: []});
            vi.stubGlobal('fetch', fetchMock);

            click('folder-edit-tracks');
            await vi.waitFor(() => expect(fetchMock).toHaveBeenCalled());
            await new Promise((resolve) => setTimeout(resolve, 0));

            expect(window.htmx.ajax).not.toHaveBeenCalled();
        });
    });
});

// Client path translation (path_mappings.client_mounts)

describe('client path translation', () => {
    afterEach(() => {
        delete document.body.dataset.clientMounts;
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    /** @param {Record<string,string>|string} map */
    const publish = (map) => {
        document.body.dataset.clientMounts = typeof map === 'string' ? map : JSON.stringify(map);
    };

    it('reports no client mounts when the layout published none', () => {
        expect(hasClientMounts()).toBe(false);
        expect(clientMounts()).toEqual({});
    });

    it('reports no client mounts for an explicitly empty map', () => {
        publish({});
        expect(hasClientMounts()).toBe(false);
    });

    it('reads the map published by the layout', () => {
        publish({ 'z:': '/srv/library/media' });
        expect(hasClientMounts()).toBe(true);
        expect(clientMounts()).toEqual({ 'z:': '/srv/library/media' });
    });

    it('survives malformed JSON without throwing', () => {
        publish('{not json');
        expect(clientMounts()).toEqual({});
        expect(hasClientMounts()).toBe(false);
    });

    it('rewrites a server path to the client prefix', () => {
        publish({ 'z:': '/srv/library/media', 'x:': '/srv/library/downloads' });
        expect(toClientPath('/srv/library/media/Series/Show/ep.mkv')).toBe('z:\\Series\\Show\\ep.mkv');
        expect(toClientPath('/srv/library/downloads/thing.mkv')).toBe('x:\\thing.mkv');
    });

    it('leaves an unmapped path untouched', () => {
        publish({ 'z:': '/srv/library/media' });
        expect(toClientPath('/srv/other/file.mkv')).toBe('/srv/other/file.mkv');
    });

    it('is a no-op when no mapping is configured', () => {
        expect(toClientPath('/srv/library/media/x.mkv')).toBe('/srv/library/media/x.mkv');
    });

    it('separates the folder client path and copies every selected folder', async () => {
        publish({'Z:': '/media'});
        vi.stubGlobal('isSecureContext', true);
        const writeText = vi.fn(() => Promise.resolve());
        vi.stubGlobal('navigator', {clipboard: {writeText}});

        showFolderContextMenu(20, 20, '/media/Beta', 'Beta', ['/media/Beta', '/media/Alpha']);

        const clientItem = document.querySelector('[data-action="copy-folderpath-client"]');
        expect(clientItem?.previousElementSibling?.classList.contains('menu-heading')).toBe(true);
        clientItem.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await vi.waitFor(() => expect(writeText).toHaveBeenCalledWith('Z:\\Alpha\nZ:\\Beta'));
    });

    it('copies client paths for a mixed selection of files and folders', async () => {
        publish({'Z:': '/media'});
        vi.stubGlobal('isSecureContext', true);
        const writeText = vi.fn(() => Promise.resolve());
        vi.stubGlobal('navigator', {clipboard: {writeText}});
        document.body.innerHTML = '<table><tbody>'
            + '<tr class="media-row" data-row-id="7" data-file-path="/media/Beta.mkv"></tr>'
            + '<tr class="folder-row" data-path="/media/Alpha"></tr>'
            + '</tbody></table>';

        showMixedContextMenu(
            20,
            20,
            [{type: 'file', id: 7, path: '/media/Beta.mkv'}, {type: 'folder', path: '/media/Alpha', name: 'Alpha'}],
            [{id: 7, path: '/media/Beta.mkv'}],
            [{path: '/media/Alpha'}],
        );

        const clientItem = document.querySelector('[data-action="copy-paths-client"]');
        expect(clientItem?.previousElementSibling?.classList.contains('menu-heading')).toBe(true);
        clientItem.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await vi.waitFor(() => expect(writeText).toHaveBeenCalledWith('Z:\\Alpha\nZ:\\Beta.mkv'));
    });

    // Only the LEADING mount root translates. The old implementation was an unanchored
    // split/join that rewrote every occurrence ('z:/az:/b'), faithfully matching an
    // equally wrong str_replace() on the PHP side. This test used to pin that bug as
    // parity. Both sides now share the anchored rule, pinned against
    // tests/Fixtures/path-display-vectors.json.
    it('translates only the leading mount root, matching MountMap::mapServerToClient', () => {
        publish({ 'z:': '/srv/library/media' });
        expect(toClientPath('/srv/library/media/a/srv/library/media/b'))
            .toBe('z:\\a\\srv\\library\\media\\b');
    });
});

// Outside-click dismissal survives inner non-action clicks (regression)
//
// The outside-click dismiss listener was registered with {once: true}: any
// click that bubbled to document first, including one INSIDE the menu on a
// non-action region (the header, a separator, a submenu parent, a disabled
// item). Consumed the one-shot listener without dismissing. After that the
// menu could never be dismissed by clicking elsewhere on the page.
describe('context menu outside-click dismissal', () => {
    afterEach(() => {
        // Dismiss any menu left behind so the module's document listener is removed.
        document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}));
        document.querySelectorAll('.ctx-menu').forEach((el) => el.remove());
        document.body.innerHTML = '';
    });

    /** Flush the setTimeout(0) that arms the outside-click listener. */
    const armed = () => new Promise((resolve) => setTimeout(resolve, 0));

    it('still dismisses on an outside click after a click on a non-action menu region', async () => {
        document.body.innerHTML = '<div id="outside-target"></div>';
        showFolderContextMenu(10, 10, '/library/Show', 'Show');
        const menu = document.querySelector('.ctx-menu');
        expect(menu).not.toBeNull();
        await armed();

        // Click a non-action region inside the menu (the header). The menu
        // must stay open, and the dismiss listener must survive.
        const header = menu.querySelector('.menu-heading');
        expect(header).not.toBeNull();
        header.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        expect(document.querySelector('.ctx-menu')).not.toBeNull();

        // A genuine outside click must still dismiss it.
        document.getElementById('outside-target')
            .dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        expect(document.querySelector('.ctx-menu')).toBeNull();
    });

    it('re-presenting a menu replaces the previous one and its listener', async () => {
        document.body.innerHTML = '<div id="outside-target"></div>';
        showFolderContextMenu(10, 10, '/library/A', 'A');
        await armed();
        showFolderContextMenu(20, 20, '/library/B', 'B');
        await armed();

        expect(document.querySelectorAll('.ctx-menu').length).toBe(1);

        document.getElementById('outside-target')
            .dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        expect(document.querySelector('.ctx-menu')).toBeNull();
    });
});

describe('dialog lifecycle', () => {
    beforeAll(() => {
        wireCtxDialogHtmxEvents();
    });

    it('focuses the first editable text input of a loaded dialog, never a read-only combobox face', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor">
                <input type="text" class="combobox-input" readonly value="All languages">
                <input type="text" name="title" value="Pilot">
            </div>`;

        document.getElementById('ctx-dialog-anchor').dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));

        expect(document.activeElement).toBe(document.querySelector('input[name="title"]'));
    });

    it('shows delayed submit feedback only for the CTX form request', () => {
        vi.useFakeTimers();
        document.body.innerHTML = `<div id="ctx-dialog-anchor"><form hx-post="/partials/ctx-dialog/bulk-rename">
            <input hx-get="/partials/preview"><button type="submit">Rename</button>
        </form></div>`;
        const form = document.querySelector("form");
        const preview = document.querySelector("input");
        const button = document.querySelector("button");

        preview.dispatchEvent(new CustomEvent("htmx:beforeRequest", {bubbles: true, detail: {elt: preview}}));
        vi.advanceTimersByTime(300);
        expect(button.disabled).toBe(false);
        expect(button.querySelector(".ctx-button-spinner")).toBeNull();

        form.dispatchEvent(new CustomEvent("htmx:beforeRequest", {bubbles: true, detail: {elt: form}}));
        expect(button.disabled).toBe(true);
        vi.advanceTimersByTime(300);
        expect(button.querySelector(".ctx-button-spinner")).not.toBeNull();
        form.dispatchEvent(new CustomEvent("htmx:afterRequest", {bubbles: true, detail: {elt: form}}));
        expect(button.disabled).toBe(false);
        expect(button.querySelector(".ctx-button-spinner")).toBeNull();
        vi.useRealTimers();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });


});

describe('release info form', () => {
    it('enables the changed marker only after the user edits a field', () => {
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor">
                <form id="release-info-form">
                    <input type="hidden" name="changed[]" value="release_group" disabled data-changed-for="release_group">
                    <input data-release-field="release_group" data-mixed="0" data-original="LAZY" value="LAZY">
                </form>
            </div>`;

        const anchor = document.getElementById('ctx-dialog-anchor');
        anchor.dispatchEvent(new CustomEvent('htmx:afterSettle', {bubbles: true}));

        const changed = document.querySelector('[data-changed-for="release_group"]');
        const input = document.querySelector('[data-release-field="release_group"]');
        expect(changed.disabled).toBe(true);

        input.value = 'FOO';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        expect(changed.disabled).toBe(false);
    });
});

// Row lookups

describe('the row lookups', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('answers null for a row the grid does not hold', () => {
        document.body.innerHTML = '<div id="media-table-wrapper"></div>';
        expect(getMediaRowById(99)).toBeNull();
    });

    it('prefers the row dataset over the rendered cell', () => {
        const row = rowEl({ id: 7, filename: 'from-dataset.mkv', cellText: 'from-cell.mkv' });
        expect(getFilenameFromRow(row)).toBe('from-dataset.mkv');
    });

    it('falls back to the rendered cell, then to the caller default', () => {
        expect(getFilenameFromRow(rowEl({ id: 7, cellText: 'from-cell.mkv' }))).toBe('from-cell.mkv');
        expect(getFilenameFromRow(rowEl({ id: 7 }), 'Unnamed')).toBe('Unnamed');
        expect(getFilenameFromRow(null, 'Unnamed')).toBe('Unnamed');
    });

    it('treats a whitespace-only dataset name as absent', () => {
        expect(getFilenameFromRow(rowEl({ id: 7, filename: '   ', cellText: 'from-cell.mkv' })))
            .toBe('from-cell.mkv');
    });
});

// The selection a destructive action takes rows out of

describe('dropFilesFromSelection()', () => {
    beforeEach(() => {
        window.appState.selectedRowIds = new Set([1, 2]);
        window.appState.selectedFileIdToPath = new Map([[1, '/media/a.mkv'], [2, '/media/b.mkv']]);
    });

    /**
     * The selection has to go with the row. Left behind, the next bulk action is aimed at
     * an id the table no longer shows, and the count in the toolbar disagrees with what
     * is on screen.
     */
    it('forgets the selection the files carried', () => {
        dropFilesFromSelection([1]);

        expect(window.appState.selectedRowIds.has(1)).toBe(false);
        expect(window.appState.selectedFileIdToPath.has(1)).toBe(false);
        expect(window.appState.selectedRowIds.has(2)).toBe(true);
    });
});

describe('dropFolderFromSelection()', () => {
    beforeEach(() => {
        window.appState.selectedRowIds = new Set([1, 2, 3]);
        window.appState.selectedFileIdToPath = new Map([
            [1, '/media/movies/Feature/Season 01/a.mkv'],
            [2, '/media/movies/Other/b.mkv'],
            [3, '/media/movies/Feature 2/c.mkv'],
        ]);
        window.appState.selectedFolderPaths = new Set(['/media/movies/Feature', '/media/movies/Feature/Season 01', '/media/movies/Other']);
    });

    /**
     * Descendants go too. A title-scope move is launched from a season row in grouped
     * view, so the event names the promoted title path while the row names Season 01.
     */
    it('drops the folder, its descendant folders and the files inside them', () => {
        dropFolderFromSelection('/media/movies/Feature/');

        expect([...window.appState.selectedFolderPaths]).toEqual(['/media/movies/Other']);
        expect(window.appState.selectedRowIds.has(1)).toBe(false);
        expect(window.appState.selectedRowIds.has(2)).toBe(true);
    });

    /**
     * A sibling whose name merely starts with the same characters is a different folder.
     * Matching on the bare prefix took "Feature 2" out with "Feature".
     */
    it('leaves a sibling whose name merely starts the same way', () => {
        dropFolderFromSelection('/media/movies/Feature');

        expect(window.appState.selectedRowIds.has(3)).toBe(true);
    });
});


// Copying values out of the menu

describe('copyContextValues()', () => {
    let writeText;

    beforeEach(() => {
        vi.stubGlobal('isSecureContext', true);
        writeText = vi.fn(() => Promise.resolve());
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        table([
            rowEl({ id: 1, path: '/media/movies/Beta.mkv', filename: 'Beta.mkv' }),
            rowEl({ id: 2, path: '/media/movies/Alpha 10.mkv', filename: 'Alpha 10.mkv' }),
            rowEl({ id: 3, path: '/media/movies/Alpha 2.mkv', filename: 'Alpha 2.mkv' }),
        ]);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('copies the full paths, one per line', async () => {
        await copyContextValues([1, 2], 'path');

        expect(writeText).toHaveBeenCalledWith('/media/movies/Alpha 10.mkv\n/media/movies/Beta.mkv');
    });

    it('copies the containing directory for the base-path mode', async () => {
        await copyContextValues([1], 'basepath');

        expect(writeText).toHaveBeenCalledWith('/media/movies');
    });

    it('copies filenames, and drops the extension when asked', async () => {
        await copyContextValues([1], 'filename');
        expect(writeText).toHaveBeenLastCalledWith('Beta.mkv');

        await copyContextValues([1], 'filenamenoext');
        expect(writeText).toHaveBeenLastCalledWith('Beta');
    });

    /**
     * Numeric-aware ordering, so a copied list reads the way the table does. Plain
     * lexicographic sorting puts "Alpha 10" before "Alpha 2".
     */
    it('sorts the copied values the way the table orders them', async () => {
        await copyContextValues([1, 2, 3], 'filename');

        expect(writeText).toHaveBeenCalledWith('Alpha 2.mkv\nAlpha 10.mkv\nBeta.mkv');
    });

    it('says so rather than copying an empty string when nothing resolves', async () => {
        await copyContextValues([99], 'path');

        expect(writeText).not.toHaveBeenCalled();
    });

    /**
     * The async Clipboard API is unavailable on an insecure origin, which is exactly how
     * a LAN install is reached. The execCommand path is what keeps Copy working there.
     */
    it('falls back to the legacy copy when the clipboard API is missing', async () => {
        vi.stubGlobal('navigator', {});
        document.execCommand = vi.fn(() => true);

        await copyContextValues([1], 'path');

        expect(document.execCommand).toHaveBeenCalledWith('copy');
        delete document.execCommand;
    });

    it('falls back to the legacy copy when the clipboard API refuses', async () => {
        vi.stubGlobal('navigator', { clipboard: { writeText: () => Promise.reject(new Error('denied')) } });
        document.execCommand = vi.fn(() => true);

        await copyContextValues([1], 'path');

        expect(document.execCommand).toHaveBeenCalledWith('copy');
        delete document.execCommand;
    });
});

describe('a copy of files the grid does not hold', () => {
    beforeEach(() => {
        vi.stubGlobal('isSecureContext', true);
        vi.stubGlobal('navigator', {clipboard: {writeText: vi.fn(() => Promise.resolve())}});
        table([rowEl({id: 1, path: '/media/Beta.mkv', filename: 'Beta.mkv'})]);
        document.body.insertAdjacentHTML('beforeend', '<div id="actions-status"></div>');
        appState.selectedFileIdToPath.set(2, '/media/Far/Gamma.en.srt');
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        appState.selectedFileIdToPath.clear();
        document.body.innerHTML = '';
    });

    it('copies what the selection knows and says how many it left out', async () => {
        await copyContextValues([1, 2, 333], 'filenamenoext');

        expect(navigator.clipboard.writeText).toHaveBeenCalledWith('Beta\nGamma.en');
        expect(document.getElementById('actions-status').textContent)
            .toBe('Copied 2 filenames without extension to clipboard. 1 selected file is not loaded in the table and left out.');
    });

    it('never copies a placeholder name for a file it does not know', async () => {
        await copyUnifiedValues([{path: '/media/Beta.mkv', name: 'Beta.mkv'}, {path: '', name: 'File'}], 'name');

        expect(navigator.clipboard.writeText).toHaveBeenCalledWith('Beta.mkv');
        expect(document.getElementById('actions-status').textContent).toContain('1 selected file is not loaded');
    });
});

describe('copy action feedback', () => {
    const rowJson = '{\n  "id": 1,\n  "filename": "Beta.mkv",\n  "file_path": "/media/Beta.mkv",\n  "title_id": 7,\n  "columns": {\n    "file.filename": "Beta.mkv"\n  }\n}';
    const actions = [
        ['file values', () => copyContextValues([1, 2], 'path'), '/media/Alpha 2.mkv\n/media/Beta.mkv', 'Copied 2 paths to clipboard.'],
        ['mixed values', () => copyUnifiedValues([{path: '/media/Beta.mkv'}, {path: '/media/Alpha 2'}], 'path'), '/media/Alpha 2\n/media/Beta.mkv', 'Copied 2 paths to clipboard.'],
        ['mixed names', () => copyUnifiedValues([{path: '/media/Beta.mkv', name: ' Beta '}, {path: '/media/Alpha 2/'}], 'name'), 'Alpha 2\nBeta', 'Copied 2 names to clipboard.'],
        ['row JSON', () => copyRowAsJson(1), rowJson, 'Copied the row as JSON to clipboard.'],
        ['cell value', () => copyTextToClipboardSimple('  cell\nvalue  ', 'cell value (file.filename)'), '  cell\nvalue  ', 'Copied cell value (file.filename) to clipboard.'],
        ['folder name', () => copyTextToClipboardSimple('Alpha 2', 'folder name'), 'Alpha 2', 'Copied folder name to clipboard.'],
    ];

    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('isSecureContext', true);
        table([
            rowEl({id: 1, path: '/media/Beta.mkv', filename: 'Beta.mkv', cellText: 'Beta.mkv'}),
            rowEl({id: 2, path: '/media/Alpha 2.mkv', filename: 'Alpha 2.mkv'}),
        ]);
        document.querySelector('[data-row-id="1"]').dataset.titleId = '7';
        document.body.insertAdjacentHTML('beforeend', '<div id="actions-status"></div>');
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        delete document.execCommand;
        document.body.innerHTML = '';
    });

    for (const [name, copy, text, message] of actions) {
        for (const success of [true, false]) {
            it(`${name} preserves text and settles busy feedback on ${success ? 'success' : 'failure'}`, async () => {
                let resolve;
                let reject;
                const writeText = vi.fn(() => new Promise((yes, no) => { resolve = yes; reject = no; }));
                vi.stubGlobal('navigator', {clipboard: {writeText}});
                const fallbackTexts = [];
                document.execCommand = vi.fn(() => {
                    fallbackTexts.push(document.querySelector('textarea').value);
                    return false;
                });
                const pending = copy();
                const status = document.getElementById('actions-status');
                expect(writeText).toHaveBeenCalledExactlyOnceWith(text);
                expect(status.textContent).toBe('');
                await vi.advanceTimersByTimeAsync(300);
                expect(status.textContent).toBe('Copying…');
                expect(status.querySelector('.spinner')).not.toBeNull();
                if (success) resolve();
                else reject(new Error('denied'));
                await pending;
                expect(status.textContent).toBe(success ? message : 'Clipboard copy failed.');
                expect(status.classList.contains(success ? 'inline-status--success' : 'inline-status--error')).toBe(true);
                expect(status.querySelector('.spinner')).toBeNull();
                expect(fallbackTexts).toEqual(success ? [] : [text]);
                expect(document.querySelector('textarea')).toBeNull();
                await vi.advanceTimersByTimeAsync(1000);
                expect(status.textContent).toBe(success ? message : 'Clipboard copy failed.');
            });
        }

        it(`${name} cancels busy feedback before a quick copy finishes`, async () => {
            vi.stubGlobal('navigator', {clipboard: {writeText: vi.fn().mockResolvedValue()}});
            await copy();
            await vi.advanceTimersByTimeAsync(1000);
            expect(document.getElementById('actions-status').textContent).toBe(message);
            expect(document.querySelector('.spinner')).toBeNull();
        });
    }

    it.each([
        [() => copyContextValues([99], 'path'), 'Nothing to copy.'],
        [() => copyUnifiedValues([{path: ''}], 'path'), 'Nothing to copy.'],
        [() => copyRowAsJson(99), 'Row not found.'],
        [() => copyTextToClipboardSimple('', 'folder name'), 'Nothing to copy.'],
    ])('keeps the early-return error and never starts busy feedback', async (copy, message) => {
        const writeText = vi.fn();
        vi.stubGlobal('navigator', {clipboard: {writeText}});
        await copy();
        await vi.advanceTimersByTimeAsync(1000);
        const status = document.getElementById('actions-status');
        expect(status.textContent).toBe(message);
        expect(status.classList.contains('inline-status--error')).toBe(true);
        expect(writeText).not.toHaveBeenCalled();
        expect(document.querySelector('.spinner')).toBeNull();
    });
});

// Backdrop dismissal

describe('wireBackdropDismiss()', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('dismisses on a click that started and ended on the backdrop', () => {
        const overlay = overlayEl();
        const onDismiss = vi.fn();
        wireBackdropDismiss(overlay, onDismiss);

        overlay.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        overlay.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(onDismiss).toHaveBeenCalledTimes(1);
    });

    /**
     * Dragging a selection out of the dialog and releasing on the backdrop is not a
     * dismissal. It used to throw away whatever had been typed into the dialog.
     */
    it('ignores a click whose drag started inside the dialog', () => {
        const overlay = overlayEl();
        const onDismiss = vi.fn();
        wireBackdropDismiss(overlay, onDismiss);

        /** @type {HTMLElement} */ (overlay.firstElementChild).dispatchEvent(
            new MouseEvent('mousedown', { bubbles: true }),
        );
        overlay.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(onDismiss).not.toHaveBeenCalled();
    });

    it('ignores a click that lands on the dialog itself', () => {
        const overlay = overlayEl();
        const onDismiss = vi.fn();
        wireBackdropDismiss(overlay, onDismiss);

        overlay.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        /** @type {HTMLElement} */ (overlay.firstElementChild).dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );

        expect(onDismiss).not.toHaveBeenCalled();
    });

    /** The armed state is one click only, or the next stray click dismisses too. */
    it('re-arms for each click rather than staying armed', () => {
        const overlay = overlayEl();
        const onDismiss = vi.fn();
        wireBackdropDismiss(overlay, onDismiss);

        overlay.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        overlay.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        overlay.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(onDismiss).toHaveBeenCalledTimes(1);
    });
});

describe('executeModalDismissAction()', () => {
    afterEach(() => {
        delete window.mediaUi;
    });

    /**
     * A modal that is not one of the five built-ins registers its own closer on
     * window.mediaUi. That is how a new dialog opts into the same backdrop behavior
     * without this module having to know about it.
     */
    it('runs a closer registered on the page for an action it does not know', () => {
        const closeIt = vi.fn();
        window.mediaUi = { closeSomethingNew: closeIt };

        executeModalDismissAction('closeSomethingNew');

        expect(closeIt).toHaveBeenCalledTimes(1);
    });

    it('does nothing for an action nobody registered', () => {
        expect(() => executeModalDismissAction('closeNothingAtAll')).not.toThrow();
    });

    it('does nothing when the registered entry is not callable', () => {
        window.mediaUi = { closeSomethingNew: 'not a function' };

        expect(() => executeModalDismissAction('closeSomethingNew')).not.toThrow();
    });

    it('runs a built-in closer without consulting the page', () => {
        const closeIt = vi.fn();
        window.mediaUi = { closePreviewModal: closeIt };

        executeModalDismissAction('closePreviewModal');

        expect(closeIt).not.toHaveBeenCalled();
    });
});

describe('wireDeclarativeModalBackdropDismiss()', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        delete window.mediaUi;
    });

    /**
     * The declarative wiring is what lets a server-rendered overlay opt in with one
     * attribute. It binds on document, so it must bind once for the life of the page.
     */
    it('dismisses a declared backdrop, and binds only once', () => {
        wireDeclarativeModalBackdropDismiss();
        wireDeclarativeModalBackdropDismiss();
        const closeIt = vi.fn();
        window.mediaUi = { closeDeclared: closeIt };
        document.body.insertAdjacentHTML(
            'beforeend',
            '<div id="declared" data-modal-dismiss="closeDeclared"><div class="modal-content"></div></div>',
        );
        const backdrop = /** @type {HTMLElement} */ (document.getElementById('declared'));

        backdrop.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        backdrop.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(closeIt).toHaveBeenCalledTimes(1);
    });

    /**
     * The diagnostic log distinguishes a backdrop dismissal from a button one, and the
     * distinction is made where the dismissal is handled rather than inferred afterwards.
     */
    it('tells the handler what dismissed it when the backdrop declares a reason', () => {
        wireDeclarativeModalBackdropDismiss();
        const closeIt = vi.fn();
        window.mediaUi = { closeDeclared: closeIt };
        document.body.insertAdjacentHTML(
            'beforeend',
            '<div id="declared-reason" data-modal-dismiss="closeDeclared"'
            + ' data-modal-dismiss-reason="backdrop"></div>',
        );
        const backdrop = /** @type {HTMLElement} */ (document.getElementById('declared-reason'));

        backdrop.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        backdrop.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(closeIt).toHaveBeenCalledWith('backdrop');
    });

    /**
     * The reason is opt-in per element, and this is why. Seven backdrops name
     * `dismissCtxDialog`, whose first parameter is `force`, so a reason handed to every
     * handler would skip the unsaved-input guard on all seven.
     */
    it('calls a handler that declared no reason with no argument at all', () => {
        wireDeclarativeModalBackdropDismiss();
        const closeIt = vi.fn();
        window.mediaUi = { closeDeclared: closeIt };
        document.body.insertAdjacentHTML(
            'beforeend',
            '<div id="declared-no-reason" data-modal-dismiss="closeDeclared"></div>',
        );
        const backdrop = /** @type {HTMLElement} */ (document.getElementById('declared-no-reason'));

        backdrop.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        backdrop.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(closeIt).toHaveBeenCalledWith();
    });

    it('ignores a click that began inside the dialog', () => {
        wireDeclarativeModalBackdropDismiss();
        const closeIt = vi.fn();
        window.mediaUi = { closeDeclared: closeIt };
        document.body.insertAdjacentHTML(
            'beforeend',
            '<div id="declared2" data-modal-dismiss="closeDeclared"><div class="modal-content"></div></div>',
        );
        const backdrop = /** @type {HTMLElement} */ (document.getElementById('declared2'));

        /** @type {HTMLElement} */ (backdrop.firstElementChild).dispatchEvent(
            new MouseEvent('mousedown', { bubbles: true }),
        );
        backdrop.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(closeIt).not.toHaveBeenCalled();
    });

    it('trims the declared action name before looking it up', () => {
        wireDeclarativeModalBackdropDismiss();
        const closeIt = vi.fn();
        window.mediaUi = { closeDeclared: closeIt };
        document.body.insertAdjacentHTML(
            'beforeend',
            '<div id="declared4" data-modal-dismiss="  closeDeclared  "></div>',
        );
        const backdrop = /** @type {HTMLElement} */ (document.getElementById('declared4'));

        backdrop.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        backdrop.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(closeIt).toHaveBeenCalledTimes(1);
    });

    it('ignores a backdrop that declares no action', () => {
        wireDeclarativeModalBackdropDismiss();
        document.body.insertAdjacentHTML('beforeend', '<div id="declared3" data-modal-dismiss="  "></div>');
        const backdrop = /** @type {HTMLElement} */ (document.getElementById('declared3'));

        expect(() => {
            backdrop.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
            backdrop.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        }).not.toThrow();
    });
});

// Handing a selection to a task

describe('the task hand-off', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        window.appState.pickerContextOverride = null;
    });

    /**
     * The menu was opened on these rows, so the picker targets them. The checked rows stay as they
     * were, so a picker closed without a launch leaves no row checked for the next
     * right-click to inherit.
     */
    it('points the task picker at the files the menu was opened on and leaves the checked rows alone', () => {
        window.appState.selectedRowIds = new Set([9]);
        table([
            rowEl({ id: 1, path: '/tv/Show/Show S01E01.mkv', filename: 'Show S01E01.mkv' }),
            rowEl({ id: 2, path: '/tv/Show/Show S01E02.mkv', filename: 'Show S01E02.mkv' }),
            rowEl({ id: 9 }),
        ]);

        handleContextMenuAction('run-task', null, [1, 2], 'label', false, 1, '', '');

        expect(window.appState.pickerContextOverride).toEqual([
            { type: 'file', id: 1, path: '/tv/Show/Show S01E01.mkv', name: 'Show S01E01.mkv' },
            { type: 'file', id: 2, path: '/tv/Show/Show S01E02.mkv', name: 'Show S01E02.mkv' },
        ]);
        expect([...window.appState.selectedRowIds]).toEqual([9]);
    });

    it('names a file scrolled out of the table by its remembered path', () => {
        window.appState.selectedFileIdToPath = new Map([[7, '/movies/Arrival (2016)/Arrival.mkv']]);
        table([]);

        handleContextMenuAction('run-task', null, [7], 'label', true, 7, '', '');

        expect(window.appState.pickerContextOverride).toEqual([
            { type: 'file', id: 7, path: '/movies/Arrival (2016)/Arrival.mkv', name: 'Arrival.mkv' },
        ]);
        window.appState.selectedFileIdToPath = new Map();
    });

    /**
     * Folders have no table selection to borrow, so the picker is pointed at them
     * directly. Each entry named by its own last segment so the picker can list them.
     */
    it('points the task picker at folders by name', () => {
        handleFolderContextMenuAction(
            'folder-run-task',
            '/media/movies/Feature (1999)',
            'Feature (1999)',
            ['/media/movies/Feature (1999)', 'D:\\media\\Other\\'],
            null,
        );

        expect(window.appState.pickerContextOverride).toEqual([
            { type: 'folder', path: '/media/movies/Feature (1999)', name: 'Feature (1999)' },
            { type: 'folder', path: 'D:\\media\\Other\\', name: 'Other' },
        ]);
    });

    it('names an unnameable folder rather than leaving it blank', () => {
        handleFolderContextMenuAction('folder-run-task', '/', '', ['/'], null);

        expect(window.appState.pickerContextOverride[0].name).toBe('Folder');
    });
});

// Opening a path

describe('openMediaPathInNewTab()', () => {
    afterEach(() => vi.unstubAllGlobals());

    /**
     * A new tab with remembered filters cleared, so the requested path cannot be hidden by
     * state inherited from the tab it was opened from.
     */
    it('opens the path in a new tab', () => {
        const open = vi.fn();
        vi.stubGlobal('open', open);

        openMediaPathInNewTab('/media/movies/Feature');

        expect(open).toHaveBeenCalledTimes(1);
        expect(open.mock.calls[0][1]).toBe('_blank');
        expect(open.mock.calls[0][2]).toBe('noopener');
        expect(String(open.mock.calls[0][0])).toContain('Feature');
    });

    it('opens nothing for a blank path', () => {
        const open = vi.fn();
        vi.stubGlobal('open', open);

        openMediaPathInNewTab('   ');
        openMediaPathInNewTab(null);

        expect(open).not.toHaveBeenCalled();
    });
});

describe('dismissCtxDialog guards', () => {
    it('dismisses anchored dialog toasts only after closing is allowed', async () => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"><div class="modal-backdrop" id="dlg"><button id="toast-anchor"></button></div></div>';
        const dialog = document.getElementById('dlg');
        let allowClose = false;
        setCtxDialogDismissGuard(dialog, () => Promise.resolve(allowClose));
        // An anchor on screen has a height, which jsdom does not give it.
        document.getElementById('toast-anchor').getBoundingClientRect = () => ({top: 300, bottom: 330, left: 400, right: 500, width: 100, height: 30, x: 400, y: 300});
        const anchored = toast.success('Tracks changed.', {anchor: document.getElementById('toast-anchor'), timeoutMs: 0});
        const unrelated = toast.info('Background task finished.', {placement: 'stack', timeoutMs: 0});

        dismissCtxDialog();
        await Promise.resolve();
        expect(anchored.classList.contains('toast--leaving')).toBe(false);

        allowClose = true;
        dismissCtxDialog();
        await Promise.resolve();
        expect(dialog.isConnected).toBe(false);
        expect(anchored.classList.contains('toast--leaving')).toBe(true);
        expect(unrelated.classList.contains('toast--leaving')).toBe(false);
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('keeps the dialog when the guard resolves false', async () => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"><div class="modal-backdrop" id="dlg"></div></div>';
        setCtxDialogDismissGuard(document.getElementById('dlg'), () => Promise.resolve(false));

        dismissCtxDialog();
        await Promise.resolve();

        expect(document.getElementById('dlg')).not.toBeNull();
    });

    it('removes the dialog when the guard resolves true', async () => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"><div class="modal-backdrop" id="dlg"></div></div>';
        setCtxDialogDismissGuard(document.getElementById('dlg'), () => Promise.resolve(true));

        dismissCtxDialog();
        expect(document.getElementById('dlg')).not.toBeNull();
        await Promise.resolve();

        expect(document.getElementById('dlg')).toBeNull();
        expect(document.getElementById('ctx-dialog-anchor').innerHTML.trim()).toBe('');
    });

    it('skips the guard when force is true', () => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"><div class="modal-backdrop" id="dlg"></div></div>';
        const guard = vi.fn(() => Promise.resolve(false));
        setCtxDialogDismissGuard(document.getElementById('dlg'), guard);

        dismissCtxDialog(true);

        expect(guard).not.toHaveBeenCalled();
        expect(document.getElementById('dlg')).toBeNull();
    });

    it('removes immediately when no guard is registered', () => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"><div class="modal-backdrop" id="dlg"></div></div>';

        dismissCtxDialog();

        expect(document.getElementById('dlg')).toBeNull();
    });
});

// Fixture helpers

/** @param {{id: number|string, path?: string, filename?: string, cellText?: string, cellHtml?: string}} spec */
function rowEl(spec) {
    const tr = document.createElement('tr');
    tr.className = 'media-row';
    tr.dataset.rowId = String(spec.id);
    if (spec.path !== undefined) {
        tr.dataset.filePath = spec.path;
    }
    if (spec.filename !== undefined) {
        tr.dataset.filename = spec.filename;
    }
    if (spec.cellText !== undefined || spec.cellHtml !== undefined || spec.path !== undefined) {
        const td = document.createElement('td');
        td.setAttribute('data-column-key', 'file.filename');
        if (spec.cellHtml !== undefined) {
            td.innerHTML = spec.cellHtml;
        } else if (spec.cellText !== undefined) {
            td.textContent = spec.cellText;
        }
        if (spec.path !== undefined) {
            td.setAttribute('title', spec.path);
        }
        tr.appendChild(td);
    }

    return tr;
}

/** @param {HTMLElement[]} rows */
function table(rows) {
    document.body.innerHTML = '<div id="media-table-wrapper"><table><tbody></tbody></table></div>';
    const tbody = /** @type {HTMLElement} */ (document.querySelector('#media-table-wrapper tbody'));
    rows.forEach((row) => tbody.appendChild(row));
}

function overlayEl() {
    document.body.insertAdjacentHTML(
        'beforeend',
        '<div class="modal-backdrop"><div class="modal-content"></div></div>',
    );

    return /** @type {HTMLElement} */ (document.body.lastElementChild);
}

// The title and MusicBrainz groups of the Copy submenu, and the title rows of the Edit
// submenu, arrive from POST /ui/media/copy-values once the menu is open.
describe('the title rows of a right-click menu', () => {
    const episode = {
        key: 'file:7',
        title_id: 42,
        values: {
            title: 'Severance', title_year: 'Severance (2022)', title_code: 'Severance S01E09',
            entry_title: 'The We We Are',
        },
    };
    const severance = {id: 42, name: 'Severance', path: '/library/Severance (2022)', edit_connections: [{connection_id: 3, name: 'Sonarr Main', type: 'sonarr'}]};
    let fetchSpy;
    let previousHtmx;

    /** Answers the copy-values request with this payload. */
    function answer(data) {
        fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue({ok: true, status: 200, json: async () => ({ok: true, data})});
    }

    const submenuLabels = submenuRows;

    beforeEach(() => {
        previousHtmx = window.htmx;
        document.body.innerHTML = `
            <div id="title-tag-dialog-mount"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Severance (2022)/Season 01/E09.mkv" data-file-category="video"></tr>
                <tr class="media-row" data-row-id="8" data-file-path="/library/Severance (2022)/Season 01/E10.mkv" data-file-category="video"></tr>
                <tr class="folder-row" data-path="/library/Severance (2022)" data-title-scope="1"><td class="folder-name">Severance (2022)</td></tr>
            </tbody></table></div>`;
    });

    afterEach(() => {
        dismissContextMenu();
        fetchSpy?.mockRestore();
        window.htmx = previousHtmx;
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('groups a file\'s copies as the file, the title and the table, with each value shown', async () => {
        answer({rows: [episode], titles: [severance], member: 'Episode'});

        showContextMenu(20, 20, [7], 'E09.mkv');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        expect(submenuLabels('Copy')).toEqual([
            'Filename', 'Filename without Extension', 'Folder Path', 'Full Path',
            '--', '# Title', 'Title', 'Title and Year', 'Title and Episode', 'Episode Title',
            '--', '# Table', 'Row as JSON', 'Rows as Text',
        ]);
        expect(document.querySelector('[data-copy-key="title_code"] .menu-item-meta')?.textContent).toBe('Severance S01E09');
        const request = fetchSpy.mock.calls[0];
        expect(request[0]).toBe('/ui/media/copy-values');
        expect(JSON.parse(request[1].body)).toEqual({files: [7], folders: []});
    });

    /**
     * A selection of the whole Media table holds hundreds of thousands of rows, and reading the
     * titles of every one ran the server out of memory, so the menu reads the first 2,000 rows and
     * its Copy and Edit submenus say so.
     */
    it('reads the titles of the first 2,000 rows of a larger selection and says so', async () => {
        answer({rows: [episode], titles: [severance], member: 'Episode'});
        const selected = Array.from({length: 5000}, (_, index) => index + 1);

        showContextMenu(20, 20, selected, '5,000 files');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        const body = JSON.parse(fetchSpy.mock.calls[0][1].body);
        expect(body.files).toEqual(selected.slice(0, 2000));
        const notes = [...document.querySelectorAll('.menu-note')].map((note) => note.textContent);
        expect(notes).toEqual([
            'Uses the titles of the first 2,000 of the 5,000 selected rows.',
            'Copies the values of the first 2,000 of the 5,000 selected rows.',
        ]);
    });

    it('puts the title\'s editors under a divider in the Edit submenu', async () => {
        answer({rows: [episode], titles: [severance], member: 'Episode'});

        showContextMenu(20, 20, [7], 'E09.mkv');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        expect(submenuLabels('Edit')).toEqual(['Tracks', 'Subtitles', 'Release Info', 'Episode Cuts', '--', 'Title Metadata Choices…', 'Title Tags…', 'Title in Sonarr Main…']);
    });

    /**
     * A menu row is a flex row with a gap, so the gap stands between each of its children. The
     * words around a connection's name and the name itself sit in one label, which puts the gap
     * only between the icon and the label, rather than before and after the name.
     */
    it('keeps the words of Title in Sonarr Main together with the name in one label', async () => {
        answer({rows: [episode], titles: [severance], member: 'Episode'});

        showContextMenu(20, 20, [7], 'E09.mkv');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        const row = /** @type {HTMLElement} */ (document.querySelector('[data-action="edit-title"]'));
        const children = [...row.childNodes].filter((node) => node.nodeType === Node.ELEMENT_NODE || (node.textContent || '').trim() !== '');
        expect(children.map((node) => node.nodeType === Node.ELEMENT_NODE ? /** @type {Element} */ (node).className : 'text')).toEqual([expect.stringContaining('fa-'), 'menu-item-label']);
        expect(children[1].textContent).toBe('Title in Sonarr Main…');
    });

    /**
     * The episode order rows act on the series behind the rows, so they sit with the title rows
     * under the Edit submenu's divider in the menu of a file, a folder, and a mixed selection, and
     * never on the menu's own level. Several series get Set Episode Order in Media Servers and Pin
     * to TVDB, which set them all at once. One series gets Open in Episode Matching instead, which
     * opens its card there, because one series' order is changed only on its card.
     */
    it.each([
        ['a file', () => showContextMenu(20, 20, [7], 'E09.mkv'), [severance]],
        ['a title folder', () => showFolderContextMenu(20, 20, '/library/Severance (2022)', 'Severance (2022)'), [severance]],
        ['a mixed selection of two series', () => showMixedContextMenu(
            20,
            20,
            [{type: 'file', id: 8, path: '/library/Severance (2022)/Season 01/E10.mkv'}, {type: 'folder', path: '/library/Severance (2022)', name: 'Severance (2022)'}],
            [{id: 8, path: '/library/Severance (2022)/Season 01/E10.mkv'}],
            [{path: '/library/Severance (2022)'}],
        ), [severance, {...severance, id: 51, name: 'Pluribus'}]],
    ])('puts the episode order rows in the Edit submenu of %s', async (_name, open, titles) => {
        const place = {url: '/metadata-matches/episodes?view=orders&group=fits&q=tmdb-95396', tooltip: 'Opens Episode: Matched on the Metadata Matches page'};
        answer({rows: [episode], titles: titles.map((title) => ({...title, episode_orders: true, ...(titles.length === 1 ? {episode_matching: place} : {})})), member: 'Episode'});

        open();
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        const edit = submenuLabels('Edit');
        const divider = edit.indexOf('--');
        const several = titles.length > 1;
        const first = several ? 'Set Episode Order in Media Servers…' : 'Open in Episode Matching';
        expect(edit.slice(divider + 1)).toContain(first);
        expect(edit.indexOf(first)).toBeGreaterThan(edit.indexOf('Title Metadata Choices…'));
        expect(edit.includes('Set Episode Order in Media Servers…')).toBe(several);
        expect(edit.includes('Pin to TVDB…')).toBe(several);
        expect(edit.includes('Open in Episode Matching')).toBe(!several);
        const topLevel = Array.from(document.querySelectorAll('.ctx-menu > [data-action]')).map((node) => node.getAttribute('data-action'));
        expect(topLevel).not.toContain('set-episode-order');
        expect(topLevel).not.toContain('pin-episode-order');
        expect(topLevel).not.toContain('open-episode-matching');
        if (!several) {
            const row = /** @type {HTMLElement} */ (document.querySelector('[data-action="open-episode-matching"]'));
            expect(row.dataset.url).toBe(place.url);
            expect(row.dataset.tooltip).toBe(place.tooltip);
        }
    });

    /**
     * Open in Episode Matching names the view that lists the series, with the series found, and a
     * click opens no Set Episode Order. The click's page load is checked in the browser, because a
     * test file that runs before this one in a shared run can leave window.location fixed.
     */
    it('names the card of one series on Episode Matching and opens no Set Episode Order', async () => {
        const place = {url: '/metadata-matches/episodes?view=orders&group=switch&q=tmdb-95396', tooltip: 'Opens Episode: No Match'};
        answer({rows: [episode], titles: [{...severance, episode_orders: true, episode_matching: place}], member: 'Episode'});

        showContextMenu(20, 20, [7], 'E09.mkv');
        await vi.waitFor(() => expect(document.querySelector('[data-action="open-episode-matching"]')).not.toBeNull());
        const row = /** @type {HTMLElement} */ (document.querySelector('[data-action="open-episode-matching"]'));
        expect(row.dataset.url).toBe(place.url);
        row.click();

        expect(document.querySelector('#set-episode-order-modal')).toBeNull();
    });

    /**
     * A button that opens a series' card never depends on a media server holding the series, so the
     * one series of a menu that no media server holds opens its card too.
     */
    it('opens the card of one series that no media server holds', async () => {
        const place = {url: '/metadata-matches/episodes?view=orders&group=switch&q=tmdb-95396', tooltip: 'Opens Episode: No Match'};
        answer({rows: [episode], titles: [{...severance, episode_orders: false, episode_matching: place}], member: 'Episode'});

        showContextMenu(20, 20, [7], 'E09.mkv');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        const edit = submenuLabels('Edit');
        expect(edit).toContain('Open in Episode Matching');
        expect(edit).not.toContain('Set Episode Order in Media Servers…');
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-action="open-episode-matching"]')).dataset.url).toBe(place.url);
    });

    /** Of two series, one a media server holds, neither is the menu's one series, so neither row shows. */
    it('offers no episode order row for two series when a media server holds only one', async () => {
        answer({rows: [episode], titles: [{...severance, episode_orders: true}, {...severance, id: 51, name: 'Pluribus', episode_orders: false}], member: 'Episode'});

        showContextMenu(20, 20, [7], 'E09.mkv');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        const edit = submenuLabels('Edit');
        expect(edit).not.toContain('Open in Episode Matching');
        expect(edit).not.toContain('Set Episode Order in Media Servers…');
    });

    /** A series that no view of Episode Matching lists gets no row, and a note says why. */
    it('says why one series that Episode Matching does not list has no Open in Episode Matching', async () => {
        const why = 'Episode Matching does not list this series yet, because Tabularr has not compared its files with the episode orders of TMDB and TVDB.';
        answer({rows: [episode], titles: [{...severance, episode_orders: true, episode_matching: {why}}], member: 'Episode'});

        showContextMenu(20, 20, [7], 'E09.mkv');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        const edit = submenuLabels('Edit');
        expect(edit).not.toContain('Open in Episode Matching');
        expect(edit).not.toContain('Set Episode Order in Media Servers…');
        const note = Array.from(document.querySelectorAll('.ctx-submenu .menu-note')).map((node) => node.textContent);
        expect(note).toContain(why);
    });

    /**
     * A movie or a series has metadata provider matches, so one title's Edit submenu offers
     * Metadata Matches after Title Metadata Choices, and the row opens the dialog for that title.
     */
    it('offers Metadata Matches for one movie or series and opens its dialog', async () => {
        const load = vi.fn();
        initMetadataMatches({load, refreshDetail: vi.fn()});
        answer({rows: [episode], titles: [{...severance, matches: true}], member: 'Episode'});

        showContextMenu(20, 20, [7], 'E09.mkv');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        expect(submenuLabels('Edit')).toEqual(['Tracks', 'Subtitles', 'Release Info', 'Episode Cuts', '--', 'Title Metadata Choices…', 'Metadata Matches…', 'Title Tags…', 'Title in Sonarr Main…']);
        document.querySelector('[data-action="metadata-matches"]').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        expect(load).toHaveBeenCalledWith('/partials/ctx-dialog/metadata-matches?title_id=42');
    });

    it('opens the tag editor from the Edit submenu, with a stand-in for the lane it saves into', async () => {
        answer({rows: [episode], titles: [severance], member: 'Episode'});
        window.htmx = {ajax: vi.fn()};

        showContextMenu(20, 20, [7], 'E09.mkv');
        await vi.waitFor(() => expect(document.querySelector('[data-action="edit-tags"]')).not.toBeNull());
        document.querySelector('[data-action="edit-tags"]').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

        expect(window.htmx.ajax).toHaveBeenCalledWith('GET', '/partials/title/42/tags?edit=1', expect.objectContaining({target: '#title-tag-dialog-mount'}));
        expect(document.querySelector('[data-title-tag-stand-in] #title-tags-42')).not.toBeNull();
    });

    it('offers only Title Metadata Choices and no values for rows of two titles, and copies a title once', async () => {
        const other = {key: 'file:8', title_id: 51, values: {...episode.values, title: 'Pluribus', title_code: 'Pluribus S01E01'}};
        const secondEpisode = {...episode, key: 'file:9', values: {...episode.values, title_code: 'Severance S01E10'}};
        answer({rows: [episode, other, secondEpisode], titles: [severance, {...severance, id: 51, name: 'Pluribus'}], member: 'Episode'});
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('isSecureContext', true);
        vi.stubGlobal('navigator', {clipboard: {writeText}});

        showContextMenu(20, 20, [7, 8], '2 files selected');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        expect(submenuLabels('Edit')).toEqual(['Tracks', 'Subtitles', 'Release Info', '--', 'Title Metadata Choices…']);
        expect(document.querySelector('.ctx-menu .menu-item-meta--value')).toBeNull();

        document.querySelector('[data-copy-key="title"]').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await vi.waitFor(() => expect(writeText).toHaveBeenCalledWith('Severance\nPluribus'));

        showContextMenu(20, 20, [7, 8], '2 files selected');
        await vi.waitFor(() => expect(document.querySelector('[data-copy-key="title_code"]')).not.toBeNull());
        document.querySelector('[data-copy-key="title_code"]').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await vi.waitFor(() => expect(writeText).toHaveBeenLastCalledWith('Severance S01E09\nPluribus S01E01\nSeverance S01E10'));
    });

    it('words an album\'s rows for its tracks and leaves out what it lacks', async () => {
        answer({
            rows: [{key: 'file:7', title_id: 9, values: {title: 'Destino', title_year: 'Destino (2025)', title_code: '', entry_title: 'Alamat'}}],
            titles: [{id: 9, name: 'Destino', path: '/library/Destino', edit_connections: []}],
            member: 'Track',
        });

        showContextMenu(20, 20, [7], '01 Alamat.flac');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        expect(submenuLabels('Copy')).toEqual([
            'Filename', 'Filename without Extension', 'Folder Path', 'Full Path',
            '--', '# Title', 'Title', 'Title and Year', 'Track Title',
            '--', '# Table', 'Row as JSON', 'Rows as Text',
        ]);
        expect(submenuLabels('Edit')).toEqual(['Tracks', 'Subtitles', 'Release Info', 'Episode Cuts', '--', 'Title Metadata Choices…', 'Title Tags…']);
    });

    it('copies a track\'s MusicBrainz links in their own group, never showing them, and an album\'s once', async () => {
        const album = {
            title: 'Destino', title_year: 'Destino (2025)', title_code: '', entry_title: 'Alamat',
            musicbrainz_release_link: 'https://musicbrainz.org/release/r1',
            musicbrainz_release_group_link: 'https://musicbrainz.org/release-group/g1',
            musicbrainz_artist_link: 'https://musicbrainz.org/artist/a1',
            musicbrainz_track_link: 'https://musicbrainz.org/track/t1',
        };
        answer({
            rows: [
                {key: 'file:7', title_id: 9, values: album},
                {key: 'file:8', title_id: 9, values: {...album, entry_title: 'Bituin', musicbrainz_track_link: 'https://musicbrainz.org/track/t2'}},
            ],
            titles: [{id: 9, name: 'Destino', path: '/library/Destino', edit_connections: []}],
            member: 'Track',
        });
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('isSecureContext', true);
        vi.stubGlobal('navigator', {clipboard: {writeText}});

        showContextMenu(20, 20, [7, 8], '2 files selected');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        expect(submenuLabels('Copy')).toEqual([
            'Filename', 'Filename without Extension', 'Folder Path', 'Full Path',
            '--', '# Title', 'Title', 'Title and Year', 'Track Title',
            '--', '# MusicBrainz', 'Release Link', 'Release Group Link', 'Artist Link', 'Track Link',
            '--', '# Table', 'Row as JSON', 'Rows as Text',
        ]);
        expect(document.querySelector('[data-copy-key="musicbrainz_release_link"] .menu-item-meta')).toBeNull();

        document.querySelector('[data-copy-key="musicbrainz_release_link"]').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await vi.waitFor(() => expect(writeText).toHaveBeenCalledWith('https://musicbrainz.org/release/r1'));

        showContextMenu(20, 20, [7, 8], '2 files selected');
        await vi.waitFor(() => expect(document.querySelector('[data-copy-key="musicbrainz_track_link"]')).not.toBeNull());
        document.querySelector('[data-copy-key="musicbrainz_track_link"]').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await vi.waitFor(() => expect(writeText).toHaveBeenLastCalledWith('https://musicbrainz.org/track/t1\nhttps://musicbrainz.org/track/t2'));
    });

    it('shows no MusicBrainz link as a single track\'s value', async () => {
        answer({
            rows: [{key: 'file:7', title_id: 9, values: {title: 'Destino', entry_title: 'Alamat', musicbrainz_artist_link: 'https://musicbrainz.org/artist/a1'}}],
            titles: [{id: 9, name: 'Destino', path: '/library/Destino', edit_connections: []}],
            member: 'Track',
        });

        showContextMenu(20, 20, [7], '01 Alamat.flac');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        expect(document.querySelector('[data-copy-key="title"] .menu-item-meta')?.textContent).toBe('Destino');
        expect(document.querySelector('[data-copy-key="musicbrainz_artist_link"] .menu-item-meta')).toBeNull();
    });

    it('asks for a folder\'s title by its path, and adds nothing to a folder outside every title', async () => {
        answer({rows: [], titles: [], member: 'Episode'});

        showFolderContextMenu(20, 20, '/library/Severance (2022)', 'Severance (2022)');
        await vi.waitFor(() => expect(document.querySelector('[data-title-slot]')).toBeNull());

        expect(JSON.parse(fetchSpy.mock.calls[0][1].body)).toEqual({files: [], folders: ['/library/Severance (2022)']});
        expect(submenuLabels('Copy')).toEqual(['Folder Name', 'Folder Path']);
        expect(submenuLabels('Edit')).toEqual(['Tracks', 'Subtitles', 'Release Info']);
    });
});


describe('a menu hung from a button', () => {
    /** @type {HTMLButtonElement} */
    let button;
    /** @type {PropertyDescriptor | undefined} */
    let offsetWidth;

    /** @param {number} left */
    function placeButton(left) {
        button.getBoundingClientRect = () => /** @type {DOMRect} */ ({
            left, top: 40, width: 110, height: 32, right: left + 110, bottom: 72, x: left, y: 40, toJSON: () => ({}),
        });
    }

    beforeEach(() => {
        button = document.createElement('button');
        document.body.appendChild(button);
        // jsdom does not lay out, so the menu is given the width a browser would measure.
        offsetWidth = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'offsetWidth');
        Object.defineProperty(HTMLElement.prototype, 'offsetWidth', {configurable: true, get: () => 280});
    });

    afterEach(() => {
        dismissContextMenu();
        button.remove();
        if (offsetWidth) {
            Object.defineProperty(HTMLElement.prototype, 'offsetWidth', offsetWidth);
        }
    });

    it('lines its right edge up with a button on the right of the window', () => {
        placeButton(window.innerWidth - 400);
        const menu = presentContextMenu('<div class="menu-item">Item</div>', 0, 0, {anchor: button});

        expect(menu.style.left).toBe(`${window.innerWidth - 400 + 110 - 280}px`);
        expect(menu.style.top).toBe('76px');
    });

    it('lines its left edge up with a button on the left of the window', () => {
        placeButton(120);
        const menu = presentContextMenu('<div class="menu-item">Item</div>', 0, 0, {anchor: button});

        expect(menu.style.left).toBe('120px');
    });
});

describe('Copy Rows as Text in the row menus', () => {
    it('copies the files a file menu acts on, and the whole selection from a mixed menu', () => {
        const grid = {*heldRows() {}};
        vi.mocked(getMediaGrid).mockReturnValue(/** @type {any} */ (grid));
        try {
            showContextMenu(20, 20, [7, 8], '2 files selected');
            document.querySelector('[data-action="copy-rows-text"]')?.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
            expect(copyRows).toHaveBeenLastCalledWith(grid, {files: [7, 8], folders: []});

            showMixedContextMenu(20, 20, [{type: 'file', id: 7, path: '/library/a.mkv'}, {type: 'folder', path: '/library/Show'}],
                [{id: 7, path: '/library/a.mkv'}], [{path: '/library/Show'}]);
            document.querySelector('[data-action="copy-rows-text"]')?.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
            expect(copyRows).toHaveBeenLastCalledWith(grid, undefined);
        } finally {
            vi.mocked(getMediaGrid).mockReturnValue(null);
            dismissContextMenu();
        }
    });
});

describe("the Copy submenu heads the client's paths with Client and its system", () => {
    /** The icons of the Copy submenu's client path rows. */
    function clientIcons() {
        return Array.from(document.querySelectorAll('.ctx-submenu > .menu-item[data-action$="-client"]'))
            .map((node) => node.querySelector('i')?.className ?? '');
    }

    beforeEach(() => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValue({ok: true, status: 200, json: async () => ({ok: true, data: {rows: [], titles: []}})});
        document.body.dataset.clientMounts = JSON.stringify({'z:': '/library'});
        vi.stubGlobal('navigator', {platform: 'Win32'});
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Show/E01.mkv" data-file-category="video"></tr>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
            </tbody></table></div>`;
    });

    afterEach(() => {
        dismissContextMenu();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        delete document.body.dataset.clientMounts;
        document.body.innerHTML = '';
    });

    it("puts the server's paths among a file's names and the client's under their heading", () => {
        showContextMenu(20, 20, [7], 'E01.mkv');

        expect(submenuRows('Copy')).toEqual([
            'Filename', 'Filename without Extension', 'Folder Path', 'Full Path',
            '--', '# Client (Windows)', 'Folder Path', 'Full Path',
            '--', '# Table', 'Row as JSON', 'Rows as Text',
        ]);
        expect(clientIcons()).toEqual(['fa-brands fa-windows', 'fa-brands fa-windows']);
    });

    it("heads a Mac browser's folder path with its system and marks it with its logo", () => {
        vi.stubGlobal('navigator', {platform: 'MacIntel'});

        showFolderContextMenu(20, 20, '/library/Show', 'Show');

        expect(submenuRows('Copy')).toEqual(['Folder Name', 'Folder Path', '--', '# Client (macOS)', 'Folder Path']);
        expect(clientIcons()).toEqual(['fa-brands fa-apple']);
    });

    it('heads the client paths of a selection of files and folders', () => {
        vi.stubGlobal('navigator', {platform: 'Linux x86_64'});

        showMixedContextMenu(20, 20, [{type: 'file', id: 7}, {type: 'folder', path: '/library/Show'}], [{id: 7}], [{path: '/library/Show'}]);

        expect(submenuRows('Copy')).toEqual(['Names', 'Full Paths', '--', '# Client (Linux)', 'Full Paths', '--', '# Table', 'Rows as Text']);
        expect(clientIcons()).toEqual(['fa-brands fa-linux']);
    });

    it('leaves the Client group out without client mounts', () => {
        delete document.body.dataset.clientMounts;

        showContextMenu(20, 20, [7], 'E01.mkv');

        expect(submenuRows('Copy')).toEqual([
            'Filename', 'Filename without Extension', 'Folder Path', 'Full Path', '--', '# Table', 'Row as JSON', 'Rows as Text',
        ]);
    });
});

describe('the File submenu', () => {
    beforeEach(() => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValue({ok: true, status: 200, json: async () => ({ok: true, data: {rows: [], titles: []}})});
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Show/Season 01/E01.mkv" data-file-category="video" data-task-job-id="12"></tr>
                <tr class="media-row" data-row-id="8" data-file-path="/library/Show/Season 01/E02.mkv" data-file-category="video"></tr>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
                <tr class="folder-row" data-path="/library/Other"><td class="folder-name">Other</td></tr>
            </tbody></table></div>`;
    });

    afterEach(() => {
        dismissContextMenu();
        resetDesktopShellForTests();
        vi.restoreAllMocks();
        vi.mocked(importFromPicker).mockClear();
        vi.mocked(openUploadDialog).mockClear();
        document.documentElement.className = '';
        document.body.innerHTML = '';
    });

    /** @param {string} action */
    function click(action) {
        document.querySelector(`[data-action="${action}"]`).dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
    }

    it('puts Open Task Log under View, after History and Title History', () => {
        showContextMenu(20, 20, [7], 'E01.mkv');

        expect(submenuRows('View').slice(0, 4)).toEqual(['History', 'Title History', 'Open Task Log', '--']);
        expect(document.querySelector('.ctx-menu > [data-action="task-log"]')).toBeNull();
    });

    it('holds Move, Copy to Folder and Rename Selected Files for several files', () => {
        showContextMenu(20, 20, [7, 8], '2 files selected');

        expect(topLevelMenuLabels()).toEqual(['Run Task', 'Edit', 'Copy', 'File', 'Move to Trash']);
        expect(submenuRows('File')).toEqual(['Move to Folder…', 'Copy to Folder…', 'Rename Selected Files…']);
    });

    it("uploads into a file's own folder from a browser", () => {
        showContextMenu(20, 20, [7], 'E01.mkv');
        click('upload-files-here');

        expect(openUploadDialog).toHaveBeenCalledWith('/library/Show/Season 01', expect.any(Function));
    });

    it("imports files or folders into a file's own folder in the desktop window, and downloads nothing", () => {
        installDesktopShell(fakeTauri());

        showContextMenu(20, 20, [7], 'E01.mkv');
        expect(submenuRows('File')).toEqual([
            'Import Files Here…', 'Import Folders Here…', '--', 'Move to Folder…', 'Copy to Folder…', 'Rename…',
        ]);
        click('import-files-here');
        expect(importFromPicker).toHaveBeenLastCalledWith('/library/Show/Season 01', {folders: false});

        showContextMenu(20, 20, [7], 'E01.mkv');
        click('import-folders-here');
        expect(importFromPicker).toHaveBeenLastCalledWith('/library/Show/Season 01', {folders: true});
    });

    it('gathers a folder menu as open, the folder, Copy and File, then Move to Trash', () => {
        showFolderContextMenu(20, 20, '/library/Show', 'Show');

        expect(topLevelMenuLabels()).toEqual(['Open', 'Open in New Tab', 'Run Task', 'Scan', 'History', 'Copy', 'File', 'Move to Trash']);
        expect(submenuRows('File')).toEqual([
            'Upload Files…', '--', 'Move to Folder…', 'Copy to Folder…', 'Rename Folder…', 'Rename Files Inside…',
        ]);
        click('folder-upload-files');
        expect(openUploadDialog).toHaveBeenCalledWith('/library/Show', expect.any(Function));
    });

    /**
     * A title folder and a folder inside a title have two histories, so both stand under View, as in
     * a file's menu. A folder above the titles has one, which is a plain row, because a submenu holds
     * two rows or more.
     */
    it.each([['a title folder', '/library/Show'], ['a season', '/library/Show/Season 01']])('puts History and Title History of %s under View, after Edit', (_name, path) => {
        document.querySelector('tr.folder-row').outerHTML = `<tr class="folder-row" data-path="${path}" data-title-scope="1"><td class="folder-name">Show</td></tr>`;

        showFolderContextMenu(20, 20, path, 'Show');

        expect(topLevelMenuLabels()).toEqual(['Open', 'Open in New Tab', 'Run Task', 'Scan', 'Edit', 'View', 'Copy', 'File', 'Move to Trash']);
        expect(submenuRows('View')).toEqual(['History', 'Title History']);
        const view = document.querySelector('[data-action="folder-history"]').closest('.ctx-submenu-parent');
        expect(view.querySelector('i').className).toBe('fa-solid fa-eye');
        expect(view.nextElementSibling.classList.contains('menu-sep')).toBe(true);
    });

    it('walks into View of a title folder with the keyboard and opens each history from it', () => {
        document.querySelector('tr.folder-row').dataset.titleScope = '1';
        for (const [downs, call] of [
            [0, ['folder', {path: '/library/Show', name: 'Show', granularity: 'week'}]],
            [1, ['title', {path: '/library/Show', name: 'Show'}]],
        ]) {
            showFolderContextMenu(20, 20, '/library/Show', 'Show');
            const view = document.querySelector('[data-action="folder-history"]').closest('.ctx-submenu-parent');
            const press = (key) => document.activeElement.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true}));
            view.tabIndex = -1;
            view.focus();
            press('ArrowRight');
            expect(document.activeElement.dataset.action).toBe('folder-history');
            for (let i = 0; i < downs; i++) {
                press('ArrowDown');
            }
            press('Enter');
            expect(openHistoryModal).toHaveBeenLastCalledWith(...call);
        }
    });

    it('holds Move and Copy to Folder alone for several folders', () => {
        showFolderContextMenu(20, 20, '/library/Show', 'Show', ['/library/Show', '/library/Other']);

        expect(submenuRows('File')).toEqual(['Move to Folder…', 'Copy to Folder…']);
    });

    it('gathers a selection of files and folders as Run Task, Edit, Copy and File', () => {
        appState.selectedFileIdToPath.set('7', '/library/Show/Season 01/E01.mkv');
        try {
            showMixedContextMenu(
                20, 20,
                [{type: 'file', id: 7, path: '/library/Show/Season 01/E01.mkv'}, {type: 'folder', path: '/library/Other'}],
                [{id: 7, path: '/library/Show/Season 01/E01.mkv'}],
                [{path: '/library/Other'}],
            );

            expect(topLevelMenuLabels()).toEqual(['Run Task', 'Edit', 'Copy', 'File', 'Move to Trash']);
            expect(submenuRows('File')).toEqual(['Move to Folder…', 'Copy to Folder…', 'Rename Selected Files…']);
        } finally {
            appState.selectedFileIdToPath.clear();
        }
    });
});

describe('Download File', () => {
    /** Answers the download's probe with `answer()`, and the menu's own title read with nothing. */
    function answerDownload(answer) {
        return vi.spyOn(globalThis, 'fetch').mockImplementation(async (url) => (String(url).includes('/download')
            ? answer()
            : new Response(JSON.stringify({ok: true, data: {rows: [], titles: []}}), {status: 200})));
    }

    beforeEach(() => {
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Show/E01.mkv" data-file-category="video"></tr>
                <tr class="media-row" data-row-id="8" data-file-path="/library/Show/E02.mkv" data-file-category="video"></tr>
            </tbody></table></div>`;
    });

    afterEach(() => {
        dismissContextMenu();
        resetDesktopShellForTests();
        vi.restoreAllMocks();
        document.documentElement.className = '';
        document.body.innerHTML = '';
    });

    it('is offered for one file in a browser, and not for two or in the desktop window', () => {
        showContextMenu(20, 20, [7], 'E01.mkv');
        expect(submenuRows('File')[0]).toBe('Download File');

        showContextMenu(20, 20, [7, 8], '2 files selected');
        expect(document.querySelector('[data-action="download-file"]')).toBeNull();

        installDesktopShell(fakeTauri());
        showContextMenu(20, 20, [7], 'E01.mkv');
        expect(document.querySelector('[data-action="download-file"]')).toBeNull();
    });

    it('hands the file to the browser once the server agrees to send it', async () => {
        const fetchSpy = answerDownload(() => new Response(null, {status: 200}));
        const clicked = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () {
            expect(this.getAttribute('href')).toBe('/ui/files/7/download');
            expect(this.hasAttribute('download')).toBe(true);
        });

        showContextMenu(20, 20, [7], 'E01.mkv');
        document.querySelector('[data-action="download-file"]').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

        await vi.waitFor(() => expect(clicked).toHaveBeenCalledOnce());
        const asked = fetchSpy.mock.calls.filter((call) => call[0] === '/ui/files/7/download');
        expect(asked.map((call) => call[1].method)).toEqual(['HEAD']);
        expect(document.querySelector('a[download]')).toBeNull();
    });

    // The server answers a request that takes no JSON with a redirect to the sign-in page, which
    // the browser would follow and save as the file.
    it('asks as JSON and follows no redirect, so an expired sign-in saves no sign-in page', async () => {
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(async (url, init) => {
            if (!String(url).includes('/download')) {
                return new Response(JSON.stringify({ok: true, data: {rows: [], titles: []}}), {status: 200});
            }
            if (init.headers.Accept !== 'application/json') {
                return new Response('<!doctype html>', {status: 200});
            }
            return new Response(init.method === 'HEAD' ? null : JSON.stringify({ok: false, error: 'Authentication required.'}), {status: 401});
        });
        const clicked = vi.spyOn(HTMLAnchorElement.prototype, 'click');
        const shown = vi.spyOn(toast, 'error');

        showContextMenu(20, 20, [7], 'E01.mkv');
        document.querySelector('[data-action="download-file"]').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

        await vi.waitFor(() => expect(shown).toHaveBeenCalledWith('Authentication required.'));
        expect(clicked).not.toHaveBeenCalled();
        const asked = fetchSpy.mock.calls.filter((call) => String(call[0]).includes('/download'));
        expect(asked.map((call) => call[1].redirect)).toEqual(['error', 'error']);
    });

    it('says the file could not be downloaded when the server gives no answer', async () => {
        answerDownload(() => Promise.reject(new TypeError('redirected')));
        const clicked = vi.spyOn(HTMLAnchorElement.prototype, 'click');
        const shown = vi.spyOn(toast, 'error');

        showContextMenu(20, 20, [7], 'E01.mkv');
        document.querySelector('[data-action="download-file"]').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

        await vi.waitFor(() => expect(shown).toHaveBeenCalledWith('The file could not be downloaded.'));
        expect(clicked).not.toHaveBeenCalled();
    });

    it('says why the server refused, and starts no download', async () => {
        answerDownload(() => new Response(
            JSON.stringify({ok: false, error: {code: 'access_denied', message: 'Files can only be downloaded from a library folder.'}}),
            {status: 403, headers: {'Content-Type': 'application/json'}},
        ));
        const clicked = vi.spyOn(HTMLAnchorElement.prototype, 'click');
        const shown = vi.spyOn(toast, 'error');

        showContextMenu(20, 20, [7], 'E01.mkv');
        document.querySelector('[data-action="download-file"]').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

        await vi.waitFor(() => expect(shown).toHaveBeenCalledWith('Files can only be downloaded from a library folder.'));
        expect(clicked).not.toHaveBeenCalled();
    });
});

describe("a right-click on a folder row's crumb", () => {
    /** @type {(detail: any) => void} */
    let gridContextMenu;
    /** @type {any} */
    let grid;
    const crumbOp = {t: 'link', x: 40, w: 30, act: {path: '/library/TV/Show'}};

    /** Right-clicks the folder row, on a crumb when `act` names one. */
    function rightClick(act, link = null) {
        const event = new MouseEvent('contextmenu', {bubbles: true, cancelable: true, clientX: 30, clientY: 40});
        gridContextMenu({
            type: 'contextmenu', row: {kind: 'folder', id: '/library/TV/Show/Season 01', attrs: {path: '/library/TV/Show/Season 01'}},
            columnKey: 'file.filename', act, link, part: null, event, preventDefault: () => {},
        });
    }

    beforeEach(() => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response(JSON.stringify({ok: true, data: {rows: [], titles: []}}), {status: 200}));
        document.body.innerHTML = `
            <div id="media-table-wrapper"><table><tbody>
                <tr class="folder-row" data-path="/library/TV/Show/Season 01" data-title-scope="1" data-read-only="1"><td class="folder-name">Season 01</td></tr>
            </tbody></table></div>`;
        grid = {on: (type, handler) => {
            if (type === 'contextmenu') {
                gridContextMenu = handler;
            }
        }};
        gridBinders.length = 0;
        wireContextMenuEvents();
        gridBinders.forEach((bind) => bind(grid));
    });

    afterEach(() => {
        dismissContextMenu();
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });

    /**
     * A row shown as ".../Show/Season 01" acts on Season 01 wherever it is right-clicked. A
     * crumb above it once opened that folder's menu, so Delete there took the whole title.
     */
    it("aims the menu at the row's folder, not the crumb above it", () => {
        rightClick({path: '/library/TV/Show'}, {id: '/library/TV/Show/Season 01', op: crumbOp});

        expect(document.querySelector('.ctx-menu .menu-heading')?.textContent).toBe('Season 01');
        expect(document.querySelector('[data-action="folder-rename"]')?.classList.contains('is-disabled')).toBe(true);
    });

    it("opens the row's folder in a new tab from a crumb above it", () => {
        const opened = vi.spyOn(window, 'open').mockReturnValue(null);
        rightClick({path: '/library/TV/Show'}, {id: '/library/TV/Show/Season 01', op: crumbOp});

        document.querySelector('[data-action="folder-open-new-tab"]').dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

        expect(opened).toHaveBeenCalledOnce();
        const url = new URL(String(opened.mock.calls[0][0]), 'http://localhost');
        expect(url.searchParams.get('path')).toBe('/library/TV/Show/Season 01');
    });

    it("keeps the row's own menu for its own crumb and for the rest of the row", () => {
        rightClick({path: '/library/TV/Show/Season 01'});
        expect(document.querySelector('.ctx-menu .menu-heading')?.textContent).toBe('Season 01');

        rightClick(null);
        expect(document.querySelector('.ctx-menu .menu-heading')?.textContent).toBe('Season 01');
    });
});
