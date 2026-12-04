/**
 * Ctrl+C / Ctrl+X / Ctrl+V on the media table, carrying real files.
 *
 * Mirrors: web/assets/js/app/file-clipboard.js
 *
 * The BROWSER branch matters more here than almost anywhere else: Ctrl+C in a table is
 * ordinarily how someone copies text, and a tab has no way to put a file path on the system
 * clipboard at all. Every "does nothing in a browser" case below is guarding that.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));
vi.mock('app/media-grid', async (importOriginal) => ({...(await importOriginal()), getMediaGrid: () => ({})}));
vi.mock('app/toast', () => ({
    toast: {error: vi.fn(), success: vi.fn(), warning: vi.fn(), info: vi.fn()},
}));

vi.mock('app/drop-import', () => ({
    importPathsInto: vi.fn(() => Promise.resolve()),
}));

vi.mock('app/filters', () => ({refreshMediaTable: vi.fn()}));

vi.mock('app/row-status', () => ({queueAffectedRowsForTask: vi.fn()}));

vi.mock('app/presets', () => ({
    collectFilterParams: vi.fn(() => new URLSearchParams('q=anime&sort=name&dir=asc')),
}));

import {importPathsInto} from 'app/drop-import';
import {refreshMediaTable} from 'app/filters';
import {queueAffectedRowsForTask} from 'app/row-status';
import {focusRowKey, clearRowFocus} from 'app/row-focus';
import {selectFile} from 'app/selection-model';
import {appState} from 'app/state';
import {setServerPathsAreLocal} from 'app/client-paths';
import {toast} from 'app/toast';

import {
    foldersLeft,
    hasTextSelection,
    installFileClipboard,
    resetFileClipboardForTests,
    scanAfterPaste,
    selectedPaths,
} from 'app/file-clipboard';
import {isEditing} from 'app/shortcuts';
import {installShippedShortcuts} from './support/keyboard-shortcuts-fixture.js';

/** A stand-in for `window.__TAURI__`, recording what the page asked the shell to do. */
/**
 * THE SHAPE HERE IS THE CONTRACT WITH RUST, and a fixture that invents one gates nothing.
 * `files_from_clipboard` answers `{paths, cut}`. Serialized from `ClipboardFiles`, pinned on
 * the other side by `clipboard::tests::the_clipboard_answer_serializes_in_the_vocabulary_the_page_reads`.
 *
 * @param {string[]} clipboard The paths the OS clipboard is holding.
 * @param {boolean} cut Whether the source published a MOVE in "Preferred DropEffect".
 */
function fakeShell(clipboard = [], cut = false) {
    const calls = [];
    const listeners = [];

    return {
        calls,
        listeners,
        event: {
            listen: (name, handler, options) => {
                listeners.push({name, handler, options});
            },
        },
        core: {
            invoke: (command, args) => {
                calls.push({command, args});

                if (command === 'files_from_clipboard') {
                    return Promise.resolve({paths: clipboard, cut});
                }

                return Promise.resolve(null);
            },
        },
    };
}

/**
 * Renders the rows and checks the `.is-selected` ones through the selection model.
 *
 * The drag and the clipboard read the model, as the app does, so a class alone checks
 * nothing. A media row the fixture gave no id gets one, because every rendered media row
 * carries `data-row-id`.
 */
function tableWith(html) {
    document.body.innerHTML = `<div id="media-table-wrapper"><table><tbody>${html}</tbody></table></div>`;

    let nextId = 900;
    for (const row of document.querySelectorAll('#media-table-wrapper tr')) {
        if (!row.classList.contains('folder-row') && !row.hasAttribute('data-row-id')) {
            row.setAttribute('data-row-id', String(nextId++));
        }
        if (!row.classList.contains('is-selected')) {
            continue;
        }
        if (row.classList.contains('folder-row')) {
            appState.selectedFolderPaths.add(row.getAttribute('data-path'));
        } else {
            selectFile(Number(row.getAttribute('data-row-id')), row.getAttribute('data-file-path') || '');
        }
    }
}

function clearSelectionModel() {
    appState.selectedRowIds.clear();
    appState.selectedFolderPaths.clear();
    appState.selectedFileIdToPath.clear();
    appState.selectAllMatching = false;
}

/** Lets the copy's lookup, the invoke and the toast settle. */
async function flush() {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
}

/** @returns {KeyboardEvent} so the caller can read `defaultPrevented`. */
function press(key, {ctrl = true, shift = false, alt = false} = {}) {
    const event = new KeyboardEvent('keydown', {
        key, ctrlKey: ctrl, shiftKey: shift, altKey: alt, bubbles: true, cancelable: true,
    });
    document.dispatchEvent(event);

    return event;
}

beforeEach(() => {
    installShippedShortcuts();
    resetFileClipboardForTests();
    clearSelectionModel();
    clearRowFocus();
    vi.clearAllMocks();
    window.getSelection()?.removeAllRanges();
    document.body.innerHTML = '';
    delete document.body.dataset.clientMounts;
    delete document.body.dataset.clientFilesystem;
});

describe('installFileClipboard', () => {
    it('reports whether a shell was there to wire to', () => {
        expect(installFileClipboard(fakeShell())).toBe(true);
        expect(installFileClipboard(null)).toBe(false);
        expect(installFileClipboard({})).toBe(false);
        expect(installFileClipboard({core: {invoke: 'nope'}})).toBe(false);
    });
});

describe('copying rows onto the system clipboard', () => {
    it('sends the selected rows as a copy', async () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith(`
            <tr class="media-row is-selected" data-file-path="C:/a.mkv"></tr>
            <tr class="media-row is-selected" data-file-path="C:/b.mkv"></tr>
            <tr class="media-row" data-file-path="C:/not-selected.mkv"></tr>
        `);

        const event = press('c');
        await Promise.resolve();

        expect(event.defaultPrevented, 'the browser must not also copy the row text').toBe(true);
        expect(shell.calls[0].command).toBe('copy_files_to_clipboard');
        expect(shell.calls[0].args.intent).toBe('copy');
        expect(shell.calls[0].args.paths).toEqual(['C:\\a.mkv', 'C:\\b.mkv']);
    });

    /**
     * ONE WORD DECIDES WHETHER THE ORIGINALS SURVIVE A PASTE. It is a separate clipboard
     * format ("Preferred DropEffect") on the Rust side; get it wrong here and a Cut silently
     * becomes a second copy, or worse, a Copy becomes a move.
     */
    it('sends a cut as a cut', async () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith('<tr class="media-row is-selected" data-file-path="C:/a.mkv"></tr>');

        press('x');
        await Promise.resolve();

        expect(shell.calls[0].args.intent).toBe('cut');
    });

    /**
     * The shell hands back the gone files of a pasted cut in the form it was given them, and
     * the scan that follows needs the server's form. Client form names a drive the server has
     * never heard of.
     */
    it('sends the server form of each path beside the client form', async () => {
        document.body.dataset.clientMounts = JSON.stringify({'Z:': '/mnt/media'});
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith(`
            <tr class="media-row is-selected" data-file-path="/mnt/media/tv/a.mkv"></tr>
            <tr class="folder-row is-selected" data-path="/mnt/media/movies/Film (2020)"></tr>
        `);

        press('x');
        await Promise.resolve();

        expect(shell.calls[0].args.paths).toEqual(['Z:\\movies\\Film (2020)', 'Z:\\tv\\a.mkv']);
        expect(shell.calls[0].args.libraryPaths).toEqual(['/mnt/media/movies/Film (2020)', '/mnt/media/tv/a.mkv']);
    });

    /**
     * The Linux window runs on the server's machine, so a mount written for a Windows desktop
     * is skipped. Found in the L4 lab, where the copy handed the shell a `Z:` path it refused.
     */
    it('hands the Linux window the server path, past a Windows mount', async () => {
        document.body.dataset.clientMounts = JSON.stringify({'Z:': '/mnt/media'});
        setServerPathsAreLocal(true);
        try {
            const shell = fakeShell();
            installFileClipboard(shell);
            tableWith(`<tr class="media-row is-selected" data-file-path="/mnt/media/tv/a.mkv"></tr>`);

            press('c');
            await Promise.resolve();

            expect(shell.calls[0].args.paths).toEqual(['/mnt/media/tv/a.mkv']);
        } finally {
            setServerPathsAreLocal(false);
        }
    });

    /**
     * The paste happens in another program and the scan follows by itself, so the message at
     * Ctrl+X time says so rather than asking the user to remember a scan.
     */
    it('says that a cut, once pasted, takes the files out of the library and a scan follows', async () => {
        installFileClipboard(fakeShell());
        tableWith('<tr class="media-row is-selected" data-file-path="C:/a.mkv"></tr>');

        press('x');
        await Promise.resolve();
        await Promise.resolve();

        expect(toast.info).toHaveBeenCalledWith(
            '1 file ready to move. Pasting somewhere else moves it out of the library, and a scan of '
            + 'its folder follows the paste.',
        );
        expect(toast.info).not.toHaveBeenCalledWith(expect.stringContaining('Run Scan & Update'));
    });

    /** A plain copy says so and says nothing alarming. The originals are untouched. */
    it('confirms a copy without warning about anything', async () => {
        installFileClipboard(fakeShell());
        tableWith('<tr class="media-row is-selected" data-file-path="C:/a.mkv"></tr>');

        press('c');
        await Promise.resolve();
        await Promise.resolve();

        expect(toast.success).toHaveBeenCalledWith(expect.stringContaining('1 file copied'));
        expect(toast.info, 'nothing is moving; a warning here would be noise').not.toHaveBeenCalled();
    });

    it('falls back to the focused row when nothing is checked', async () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith(`
            <tr class="media-row" data-file-path="C:/a.mkv"></tr>
            <tr class="media-row" data-row-id="5" data-file-path="C:/b.mkv"></tr>
        `);
        focusRowKey('5');

        press('c');
        await Promise.resolve();

        expect(shell.calls[0].args.paths).toEqual(['C:\\b.mkv']);
    });

    it('copies folder rows too, so a whole directory can go out', async () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith('<tr class="folder-row is-selected" data-path="C:/Series/ANIME"></tr>');

        press('c');
        await Promise.resolve();

        expect(shell.calls[0].args.paths).toEqual(['C:\\Series\\ANIME']);
    });

    /**
     * The clipboard's consumer is the user's own machine, so a path leaves in CLIENT form.
     * The same translation the drag does. A deployment whose media lives on a NAS the desktop
     * mounts at a drive letter would otherwise put `/srv/library/media/…` on the clipboard, a
     * path no other Windows program can resolve.
     */
    it('translates server paths to the drive the client mounts them on', async () => {
        document.body.dataset.clientMounts = JSON.stringify({'z:': '/srv/library/media'});
        document.body.dataset.clientFilesystem = 'windows';
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith('<tr class="media-row is-selected" data-file-path="/srv/library/media/S/ep.mkv"></tr>');

        press('c');
        await Promise.resolve();

        expect(shell.calls[0].args.paths).toEqual(['z:\\S\\ep.mkv']);
    });

    /**
     * AND WITH NOTHING TO COPY IT MUST LET THE KEYSTROKE GO. Ctrl+C on a page where no row
     * is checked is someone copying text; swallowing it would break that for a gesture nobody
     * made, and the failure is invisible until a user complains that copy "sometimes" fails.
     */
    it('leaves Ctrl+C alone when there is no row to copy', () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith('<tr class="media-row" data-file-path="C:/a.mkv"></tr>');

        const event = press('c');

        expect(event.defaultPrevented, 'the browser still owns this keystroke').toBe(false);
        expect(shell.calls).toEqual([]);
    });

    /**
     * AND never FROM INSIDE A FIELD. Ctrl+C in the search box or the path bar is text
     * copying and always was. This is the case most likely to be reported as "the app broke
     * copy and paste".
     */
    it('never takes the keystroke while the caret is in a field', () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith('<tr class="media-row is-selected" data-file-path="C:/a.mkv"></tr>');

        for (const markup of ['<input id="f">', '<textarea id="f"></textarea>',
            '<div id="f" contenteditable="true"></div>']) {
            document.body.insertAdjacentHTML('beforeend', markup);
            const field = document.getElementById('f');
            if (field.isContentEditable === undefined) {
                // jsdom does not compute contentEditable; assert on the attribute path instead.
                Object.defineProperty(field, 'isContentEditable', {value: true, configurable: true});
            }
            field.focus();

            const event = press('c');

            expect(event.defaultPrevented, `${markup} owns its own Ctrl+C`).toBe(false);
            expect(shell.calls, `${markup} must not reach the clipboard command`).toEqual([]);
            field.remove();
        }
    });

    it('ignores the shortcut with extra modifiers held', () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith('<tr class="media-row is-selected" data-file-path="C:/a.mkv"></tr>');

        press('c', {shift: true});
        press('c', {alt: true});
        press('c', {ctrl: false});

        expect(shell.calls).toEqual([]);
    });

    it('does nothing at all in a browser tab', () => {
        installFileClipboard(null);
        tableWith('<tr class="media-row is-selected" data-file-path="C:/a.mkv"></tr>');

        const event = press('c');

        expect(event.defaultPrevented, 'a tab keeps the browser\'s own copy').toBe(false);
    });

    it('reports a clipboard the OS would not write', async () => {
        const shell = fakeShell();
        shell.core.invoke = () => Promise.reject(new Error('Another program is holding it.'));
        installFileClipboard(shell);
        tableWith('<tr class="media-row is-selected" data-file-path="C:/a.mkv"></tr>');

        press('c');
        await Promise.resolve();
        await Promise.resolve();

        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('Another program'));
        expect(toast.success, 'a failed copy must not claim to have copied').not.toHaveBeenCalled();
    });
});

/**
 * THE SELECTION IS THE MODEL, NOT THE ROWS ON SCREEN.
 *
 * Virtual scroll keeps about three pages of rows in the DOM. A copy that read the checked rows
 * put 600 of 2,404 selected files on the clipboard and said "600 files copied", and a cut then
 * pasted as a move of part of the selection. Every case here has more selected than rendered.
 */
describe('copying a selection larger than the rows on screen', () => {
    // The `fetch` and `console.warn` spies. Vitest 4 restores spies alone here, so the
    // module mocks keep their implementations.
    afterEach(() => {
        vi.restoreAllMocks();
    });

    /**
     * A stand-in for `postJson`, answering the path lookup.
     *
     * @param {object|Error} answer the JSON body, or an Error to reject with
     * @param {number} [status]
     */
    function fakePost(answer, status = 200) {
        const calls = [];
        const post = (url, init) => {
            const payload = JSON.parse(String(init.body));
            calls.push({url, payload, headers: init.headers});
            if (answer instanceof Error) {
                return Promise.reject(answer);
            }

            return Promise.resolve({ok: status >= 200 && status < 300, status, json: () => Promise.resolve(answer)});
        };
        post.calls = calls;

        return post;
    }

    it('copies every selected file whose path the model holds, rendered or not', async () => {
        tableWith('<tr class="media-row is-selected" data-row-id="1" data-file-path="C:/on-screen.mkv"></tr>');
        for (let id = 2; id <= 2404; id++) {
            selectFile(id, `C:/off-screen/${id}.mkv`);
        }
        const post = fakePost(new Error('the model had every path, so nothing should be asked'));

        const {paths, refusal} = await selectedPaths(post);

        expect(refusal).toBe('');
        expect(paths).toHaveLength(2404);
        expect(paths[0]).toBe('C:\\on-screen.mkv');
        expect(paths[2403]).toBe('C:\\off-screen\\2404.mkv');
        expect(post.calls).toEqual([]);
    });

    it('asks the server for the ids that arrived without a path', async () => {
        selectFile(1, '/media/a.mkv');
        selectFile(2);
        selectFile(3);
        const post = fakePost({ok: true, files: [{id: 2, path: '/media/b.mkv'}, {id: 3, path: '/media/c.mkv'}], over_limit: false});

        const {paths, missing} = await selectedPaths(post);

        expect(post.calls).toHaveLength(1);
        expect(post.calls[0].url).toBe('/ui/media/selection/paths');
        expect(post.calls[0].payload).toEqual({files: [2, 3]});
        expect(new Headers(post.calls[0].headers).get('X-CSRF-Token')).toBe('test-csrf');
        expect(paths).toEqual(['/media/a.mkv', '/media/b.mkv', '/media/c.mkv']);
        expect(missing).toBe(0);
    });

    /**
     * Select all checks ids straight from the server's filter query, so the server answers the
     * whole set under the same filters. The sort goes, as it does for `/ui/media/ids`.
     */
    it('resolves select all through the table filters', async () => {
        selectFile(1, '/media/a.mkv');
        selectFile(2);
        appState.selectAllMatching = true;
        const post = fakePost({ok: true, files: [{id: 1, path: '/media/a.mkv'}, {id: 2, path: '/media/b.mkv'}], over_limit: false});

        const {paths} = await selectedPaths(post);

        expect(post.calls[0].url).toBe('/ui/media/selection/paths?q=anime');
        expect(post.calls[0].payload).toEqual({all_matching: true});
        expect(paths).toEqual(['/media/a.mkv', '/media/b.mkv']);
    });

    /** A failed lookup refuses the whole copy. Copying the known half is the bug this fixes. */
    it('refuses rather than copying part of the selection when the lookup fails', async () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        selectFile(1, '/media/a.mkv');
        selectFile(2);
        vi.spyOn(globalThis, 'fetch').mockRejectedValue(new Error('offline'));
        vi.spyOn(console, 'warn').mockImplementation(() => {});

        const event = press('x');
        await flush();

        expect(event.defaultPrevented, 'the keystroke is taken, and answered by the toast').toBe(true);
        expect(shell.calls, 'nothing reaches the clipboard').toEqual([]);
        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('nothing was put on the clipboard'));
        expect(toast.info).not.toHaveBeenCalled();
    });

    it('refuses a server error the same way', async () => {
        selectFile(2);
        vi.spyOn(console, 'warn').mockImplementation(() => {});

        const {paths, refusal} = await selectedPaths(fakePost({ok: false, error: 'database is locked'}, 500));

        expect(paths).toEqual([]);
        expect(refusal).toContain('could not be looked up');
    });

    it('refuses a selection past the cap before asking anything', async () => {
        for (let id = 1; id <= 10001; id++) {
            selectFile(id);
        }
        const post = fakePost(new Error('a refused selection must not be looked up'));

        const {paths, refusal} = await selectedPaths(post);

        expect(paths).toEqual([]);
        expect(refusal).toBe(
            'The selection has 10,001 files, more than the 10,000 the clipboard takes at once, so nothing '
            + 'was put on it. Select fewer files.',
        );
        expect(post.calls).toEqual([]);
    });

    it('refuses when the server counts more matching files than the cap', async () => {
        selectFile(1);
        appState.selectAllMatching = true;

        const {paths, refusal} = await selectedPaths(fakePost({ok: true, files: [], over_limit: true}));

        expect(paths).toEqual([]);
        expect(refusal).toContain('more files than the 10,000');
    });

    /** A file deleted since it was checked is not copied, and the toast says it was left out. */
    it('names the selected files the library no longer has', async () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        selectFile(1, '/media/a.mkv');
        selectFile(2);
        selectFile(3);
        vi.spyOn(globalThis, 'fetch').mockResolvedValue({
            ok: true,
            status: 200,
            json: () => Promise.resolve({ok: true, files: [{id: 2, path: '/media/b.mkv'}], over_limit: false}),
        });

        press('c');
        await flush();

        expect(shell.calls[0].args.paths).toEqual(['/media/a.mkv', '/media/b.mkv']);
        expect(toast.success).toHaveBeenCalledWith(
            '2 files copied. Paste anywhere that takes files. 1 file in the selection is no longer in '
            + 'the library and was left out.',
        );
    });

    /** A folder carries its tree, so the files checked inside it are not listed beside it. */
    it('folds files into a selected folder, including ones the server resolved', async () => {
        appState.selectedFolderPaths.add('/media/Show');
        selectFile(1, '/media/Show/a.mkv');
        selectFile(2);
        const post = fakePost({ok: true, files: [{id: 2, path: '/media/Show/Season 01/b.mkv'}], over_limit: false});

        expect((await selectedPaths(post)).paths).toEqual(['/media/Show']);
    });
});

describe('pasting files into the folder on screen', () => {
    it('imports what the clipboard holds through the shared import flow', async () => {
        const shell = fakeShell(['D:\\Downloads\\new.mkv', 'D:\\Downloads\\other.mkv']);
        installFileClipboard(shell);
        tableWith('');

        const event = press('v');
        await Promise.resolve();
        await Promise.resolve();

        expect(event.defaultPrevented).toBe(true);
        expect(shell.calls[0].command).toBe('files_from_clipboard');
        // The same entry point the picker and the drop use. A second implementation of "what
        // happens to imported files" is how the three would eventually disagree about the
        // Move/Copy question, which is the one that can delete someone's originals.
        expect(importPathsInto).toHaveBeenCalledWith(
            ['D:\\Downloads\\new.mkv', 'D:\\Downloads\\other.mkv'],
            '',
            document,
            {cut: false},
        );
    });

    /**
     * A CUT IN EXPLORER HAS TO ARRIVE HERE AS A CUT. The shell reads it from "Preferred
     * DropEffect"; if the page drops it, the user who pressed Ctrl+X somewhere else is shown a
     * dialog whose primary button is "Copy here", and taking that default leaves the originals
     * sitting where they have already stopped expecting them.
     */
    it('carries a cut through to the question', async () => {
        const shell = fakeShell(['D:\\Downloads\\new.mkv'], true);
        installFileClipboard(shell);
        tableWith('');

        press('v');
        await Promise.resolve();
        await Promise.resolve();

        expect(importPathsInto).toHaveBeenCalledWith(
            ['D:\\Downloads\\new.mkv'],
            '',
            document,
            {cut: true},
        );
    });

    /**
     * AND ONLY WHEN THE SHELL SAID SO. `cut` is read off an object; a shell that answers a
     * shape this code does not understand must read as "copy", never as a move. The truthy
     * default is the one that offers to relocate files nobody cut.
     */
    it('treats an answer it cannot read as a copy', async () => {
        const shell = fakeShell(['D:\\Downloads\\new.mkv']);
        shell.core.invoke = (command) => (command === 'files_from_clipboard'
            ? Promise.resolve({paths: ['D:\\Downloads\\new.mkv'], cut: 'yes'})
            : Promise.resolve(null));
        installFileClipboard(shell);
        tableWith('');

        press('v');
        await Promise.resolve();
        await Promise.resolve();

        expect(importPathsInto).toHaveBeenCalledWith(
            ['D:\\Downloads\\new.mkv'],
            '',
            document,
            {cut: false},
        );
    });

    /**
     * SILENT. A clipboard holding text or an image is the ordinary result of Ctrl+V pressed
     * out of habit. A toast for it would fire constantly and tell nobody anything.
     */
    it('says nothing when the clipboard holds no files', async () => {
        const shell = fakeShell([]);
        installFileClipboard(shell);

        press('v');
        await Promise.resolve();
        await Promise.resolve();

        expect(importPathsInto).not.toHaveBeenCalled();
        expect(toast.error).not.toHaveBeenCalled();
        expect(toast.info).not.toHaveBeenCalled();
    });

    it('drops entries that are not usable paths', async () => {
        const shell = fakeShell(['D:\\ok.mkv', '', '   ', null, 42]);
        installFileClipboard(shell);

        press('v');
        await Promise.resolve();
        await Promise.resolve();

        expect(importPathsInto).toHaveBeenCalledWith(['D:\\ok.mkv'], '', document, {cut: false});
    });

    it('reports a clipboard it could not read', async () => {
        const shell = fakeShell();
        shell.core.invoke = () => Promise.reject(new Error('nope'));
        installFileClipboard(shell);

        press('v');
        await Promise.resolve();
        await Promise.resolve();

        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('read the clipboard'));
        expect(importPathsInto).not.toHaveBeenCalled();
    });

    it('does nothing at all in a browser tab', () => {
        installFileClipboard(null);

        expect(press('v').defaultPrevented).toBe(false);
        expect(importPathsInto).not.toHaveBeenCalled();
    });
});

describe('the helpers, directly', () => {
    it('reads the selection in the order it was checked, without duplicates', async () => {
        tableWith(`
            <tr class="media-row is-selected" data-file-path="C:/a.mkv"></tr>
            <tr class="media-row is-selected" data-file-path="C:/a.mkv"></tr>
            <tr class="media-row is-selected" data-file-path="C:/b.mkv"></tr>
        `);

        expect((await selectedPaths()).paths).toEqual(['C:\\a.mkv', 'C:\\b.mkv']);
    });

    it('knows when the caret owns the keystroke', () => {
        document.body.innerHTML = '<input id="field"><span id="plain"></span>';

        expect(isEditing(), 'body is not a field').toBe(false);

        document.getElementById('field').focus();
        expect(isEditing()).toBe(true);
    });
});

/**
 * WHERE THIS DELIBERATELY STOPS COPYING EXPLORER.
 *
 * Explorer's rule is "a row is selected, so Ctrl+C means that row". That is right in a file
 * manager and wrong in a page: highlighting a filename to paste into a search box is an
 * ordinary thing to do, and the rows behind it are very likely still checked from a minute ago.
 * This was hit immediately in production. Text copied fine until a file was selected, and then it did
 * not.
 */
describe('a deliberate text selection wins over the row selection', () => {
    /** Highlight the text inside an element, the way a user drag-selecting would. */
    function highlight(el) {
        const range = document.createRange();
        range.selectNodeContents(el);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
    }

    function press(key) {
        const event = new KeyboardEvent('keydown', {
            key, ctrlKey: true, bubbles: true, cancelable: true,
        });
        document.dispatchEvent(event);

        return event;
    }

    it('leaves Ctrl+C to the browser when text is highlighted', () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith('<tr class="media-row is-selected" data-file-path="C:/a.mkv"><td id="cell">Some name</td></tr>');
        highlight(document.getElementById('cell'));

        const event = press('c');

        expect(event.defaultPrevented, 'the browser copies the text').toBe(false);
        expect(shell.calls, 'the rows are not what the user just selected').toEqual([]);
    });

    it('leaves Ctrl+X alone the same way', () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith('<tr class="media-row is-selected" data-file-path="C:/a.mkv"><td id="cell">Some name</td></tr>');
        highlight(document.getElementById('cell'));

        press('x');

        expect(shell.calls).toEqual([]);
    });

    /**
     * AND A CARET IS NOT A HIGHLIGHT. A `Selection` exists at all times and clicking anywhere
     * leaves a collapsed one behind, so treating "there is a selection" as "text is selected"
     * would disable the file copy permanently after the user's first click.
     */
    it('still copies files when the selection is only a collapsed caret', async () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        tableWith('<tr class="media-row is-selected" data-file-path="C:/a.mkv"><td id="cell">Some name</td></tr>');

        const range = document.createRange();
        range.setStart(document.getElementById('cell').firstChild, 2);
        range.collapse(true);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);

        const event = press('c');
        await flush();

        expect(event.defaultPrevented).toBe(true);
        expect(shell.calls[0].command).toBe('copy_files_to_clipboard');
    });

    /** Paste is unaffected: a highlight elsewhere has nothing to do with Ctrl+V. */
    it('still pastes with text highlighted', () => {
        const shell = fakeShell(['D:\a.mkv']);
        installFileClipboard(shell);
        tableWith('<tr class="media-row"><td id="cell">Some name</td></tr>');
        highlight(document.getElementById('cell'));

        expect(press('v').defaultPrevented).toBe(true);
    });

    it('reads a highlight directly', () => {
        document.body.innerHTML = '<p id="text">hello</p>';

        expect(hasTextSelection()).toBe(false);

        highlight(document.getElementById('text'));
        expect(hasTextSelection()).toBe(true);
    });

    /**
     * AND A DOCUMENT WITH NO WINDOW MUST READ AS "NO HIGHLIGHT", NOT AS ONE. Without the
     * null guard the optional chain yields `undefined`, `String(undefined)` is the five-letter
     * word "undefined", and that trims to something. So every Ctrl+C would look like a text
     * copy and the file clipboard would be dead. jsdom always hands back a Selection, so a
     * detached document is the only way to reach this branch at all.
     */
    it('reports no highlight when the document has no window to ask', () => {
        const detached = document.implementation.createHTMLDocument('');

        expect(detached.defaultView, 'a detached document has no window').toBeNull();
        expect(hasTextSelection(detached)).toBe(false);
    });

    /** A range that spans only whitespace is not a highlight the browser can copy either. */
    it('does not count a whitespace-only range as a highlight', () => {
        document.body.innerHTML = '<p id="text">   </p>';
        highlight(document.getElementById('text'));

        expect(hasTextSelection()).toBe(false);
    });
});

/**
 * The follow-up to a cut that another program pasted.
 *
 * The shell sends `shell://cut-pasted` with the gone files in server form, pinned on the other
 * side by `paste_witness::tests::the_report_serializes_in_the_vocabulary_the_page_reads`. The
 * page queues the scan the folder watcher would have queued: the Library Scan preset, over the
 * folders the files left.
 */
describe('a cut that another program pasted', () => {
    afterEach(() => {
        vi.restoreAllMocks();
    });

    /** A stand-in for `fetch` answering the scan request with `status` and `body`. */
    function fakeFetch(status = 200, body = {ok: true, data: {queued: [{paths: ['/media/tv/Show', '/media/movies'], job_id: 51}], task_key: 'bb3ab062'}}) {
        return vi.fn(() => Promise.resolve({ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body)}));
    }

    function sentBody(fetchImpl) {
        return JSON.parse(String(fetchImpl.mock.calls[0][1].body));
    }

    it('listens for the report from the shell', () => {
        const shell = fakeShell();
        installFileClipboard(shell);

        expect(shell.listeners.map((listener) => listener.name)).toContain('shell://cut-pasted');
    });

    it('queues a Library Scan of the folders the files left', async () => {
        const fetchImpl = fakeFetch();

        await scanAfterPaste({paths: ['/media/tv/Show/a.mkv', '/media/tv/Show/b.mkv', '/media/movies/Film']}, fetchImpl);

        expect(fetchImpl).toHaveBeenCalledTimes(1);
        expect(fetchImpl.mock.calls[0][0]).toBe('/ui/libraries/scan-folders');
        expect(sentBody(fetchImpl)).toEqual({paths: ['/media/tv/Show', '/media/movies'], scan_gates: 'scan'});
        expect(queueAffectedRowsForTask).toHaveBeenCalledWith('bb3ab062', [], ['/media/tv/Show', '/media/movies'], '51');
        expect(toast.info).toHaveBeenCalledWith(
            'The 3 files you cut were pasted somewhere else. A scan of their old folders is queued.',
            {placement: 'stack'},
        );
    });

    it('runs when the shell reports through the listener', async () => {
        const shell = fakeShell();
        installFileClipboard(shell);
        const fetchImpl = fakeFetch();
        vi.spyOn(globalThis, 'fetch').mockImplementation(fetchImpl);

        shell.listeners.find((listener) => listener.name === 'shell://cut-pasted')
            .handler({payload: {paths: ['C:/Media/a.mkv']}});
        await flush();

        expect(sentBody(fetchImpl)).toEqual({paths: ['C:/Media'], scan_gates: 'scan'});
        expect(toast.info).toHaveBeenCalledWith(
            'The file you cut was pasted somewhere else. A scan of its old folder is queued.',
            {placement: 'stack'},
        );
    });

    /**
     * A render of the whole table queues its own Scan & Update of folders with missing rows
     * when auto-scan is on, which doubled every paste's scan in the VM 135 hand test. The rows
     * follow the scan job instead.
     */
    it('leaves the table unrendered so auto-scan does not queue a second scan', async () => {
        await scanAfterPaste({paths: ['/media/tv/Show/a.mkv']}, fakeFetch());

        expect(refreshMediaTable).not.toHaveBeenCalled();
    });

    /** A scan of the same folders already waiting covers this paste too. */
    it('counts a scan already queued for those folders as queued', async () => {
        await scanAfterPaste({paths: ['/media/a.mkv']}, fakeFetch(409, {ok: false, error: 'Scan already running for these paths.'}));

        expect(toast.info).toHaveBeenCalledWith(expect.stringContaining('is queued'), {placement: 'stack'});
        expect(toast.error).not.toHaveBeenCalled();
    });

    it('names the scan to run when the queue refused it', async () => {
        await scanAfterPaste({paths: ['/media/a.mkv']}, fakeFetch(500, {ok: false, error: 'The queue is full.'}));

        expect(toast.error).toHaveBeenCalledWith(
            'The file you cut was pasted somewhere else, and the scan of its old folder could not be '
            + 'queued: The queue is full. Run Scan & Update on that folder.',
        );
    });

    it('does nothing with a report it cannot read', async () => {
        const fetchImpl = fakeFetch();

        await scanAfterPaste(undefined, fetchImpl);
        await scanAfterPaste({paths: 'not a list'}, fetchImpl);
        await scanAfterPaste({paths: ['', 7, null]}, fetchImpl);

        expect(fetchImpl).not.toHaveBeenCalled();
        expect(queueAffectedRowsForTask).not.toHaveBeenCalled();
        expect(toast.info).not.toHaveBeenCalled();
    });

    /** A scan of a folder that is gone is refused, so a moved folder scans its parent. */
    it('finds the folder each path sat in, roots included', () => {
        expect(foldersLeft(['/media/tv/Show', '/media/tv/Show/', 'C:\\Media\\Film\\f.mkv'])).toEqual(['/media/tv', 'C:/Media/Film']);
        expect(foldersLeft(['/a.mkv', 'D:/b.mkv', 'D:\\c.mkv'])).toEqual(['/', 'D:/']);
        expect(foldersLeft(['relative.mkv'])).toEqual([]);
    });
});
