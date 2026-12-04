/**
 * Dragging rows out of the media table to other programs.
 *
 * Mirrors: web/assets/js/app/desktop-drag.js
 *
 * A drag starts on the canvas grid: a press on the canvas is hit tested to a row, and the drag
 * carries a copy of that row. The tests write the copies as `tr` rows (see
 * support/grid-row-copies-fixture.js) and press the canvas with the grid's hit test aimed at
 * one of them.
 *
 * The shell is installed through `installDesktopShell()`, which is how the app reaches
 * `installDragOut()`, so the browser branch is the same `installDesktopShell(null)` the app
 * takes in a tab. The BROWSER branch is tested as carefully as the shell branch.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

// A failed drag is only visible to the user as a toast, so the toast is what the test asserts.
vi.mock('app/toast', () => ({
    toast: {error: vi.fn(), success: vi.fn(), warning: vi.fn(), info: vi.fn()},
}));

vi.mock('app/filters', () => ({refreshMediaTable: vi.fn()}));

vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));

/** @type {any} */
let grid = null;
vi.mock('app/media-grid', async (importOriginal) => ({
    ...(await importOriginal()),
    getMediaGrid: () => grid,
}));

import {appState} from 'app/state';
// The selection is only ever checked THROUGH the model, so the tests below set it up that way
// too - a hand-added `.is-selected` is a class the model has never heard of.
import {applyModelToDom, selectFile} from 'app/selection-model';
import {refreshMediaTable} from 'app/filters';
import {toast} from 'app/toast';

import {installDesktopShell, resetDesktopShellForTests} from 'app/desktop-shell';
import {dragPathsFor, setDragPlatform, startNativeDrag} from 'app/desktop-drag';
import {getFocusedKey, clearRowFocus} from 'app/row-focus';
import {setServerPathsAreLocal} from 'app/client-paths';

/**
 * The real `core.Channel`: an object the plugin receives by its `toJSON()` wire form, whose
 * `onmessage` the host calls back on.
 */
class FakeChannel {
    constructor() {
        this.onmessage = null;
        FakeChannel.last = this;
    }

    toJSON() {
        return '__CHANNEL__:1';
    }
}

/** A stand-in for `window.__TAURI__`, recording what the page asked the shell to do. */
function fakeShell() {
    const calls = [];
    const listeners = new Map();

    return {
        calls,
        listeners,
        core: {
            Channel: FakeChannel,
            invoke: (command, args) => {
                if (command !== 'get_open_action' && command !== 'shell_info') {
                    calls.push({command, args});
                }

                if (command === 'shell_info') {
                    return Promise.resolve({desktop: true, platform: 'windows', version: '0.1.0'});
                }
                if (command === 'get_open_action') {
                    return Promise.resolve('player');
                }

                return Promise.resolve(null);
            },
        },
        event: {
            listen: (name, handler) => {
                listeners.set(name, handler);

                return Promise.resolve(() => {});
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
    document.body.innerHTML = `<div id="media-table-wrapper"><canvas id="grid-canvas"></canvas><table><tbody>${html}</tbody></table></div>`;
    const canvas = document.getElementById('grid-canvas');
    grid = {
        canvas,
        aimed: null,
        hitAt() {
            const row = this.aimed;
            if (!row) {
                return null;
            }
            return {row: row.classList.contains('folder-row')
                ? {kind: 'folder', id: row.getAttribute('data-path')}
                : {kind: 'file', id: Number(row.getAttribute('data-row-id'))}};
        },
    };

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

/**
 * Where an event aimed at `el` lands: the canvas, with the grid's hit test aimed at the row
 * `el` is in, or `el` itself when it is in no row.
 *
 * @param {Element} el
 * @returns {Element}
 */
function aim(el) {
    const row = el.closest('tr.media-row, tr.folder-row');
    if (grid !== null) {
        grid.aimed = row;
    }
    return row && grid !== null ? grid.canvas : el;
}

/**
 * A left drag from the row `el` is in: a press on the canvas, then its `dragstart`.
 *
 * @param {Element} el
 * @returns {Event} the dragstart
 */
function dragFromRow(el) {
    const target = aim(el);
    target.dispatchEvent(new Event('mousedown', {bubbles: true}));
    const event = new Event('dragstart', {bubbles: true, cancelable: true});
    target.dispatchEvent(event);
    return event;
}

function clearSelectionModel() {
    appState.selectedRowIds.clear();
    appState.selectedFolderPaths.clear();
    appState.selectedFileIdToPath.clear();
    appState.selectAllMatching = false;
}

beforeEach(() => {
    resetDesktopShellForTests();
    clearSelectionModel();
    clearRowFocus();
    grid = null;
    vi.clearAllMocks();
    document.documentElement.className = '';
    document.body.innerHTML = '';
    document.head.innerHTML = '';
});

/**
 * Every path this module emits is consumed by the user's own OS, never by the server. So it
 * has to leave in client form. Both halves were found on real data: the
 * live library stores server paths (`/srv/library/media/…`, a NAS the desktop mounts at `Z:`),
 * and a locally-configured Windows library stores `F:/Youtube/…` with the app's own forward
 * slashes, which the shell will not reliably accept.
 */
describe('paths handed to the OS', () => {
    function withMounts(mounts, filesystem = 'windows') {
        document.body.dataset.clientMounts = JSON.stringify(mounts);
        document.body.dataset.clientFilesystem = filesystem;
    }

    afterEach(() => {
        delete document.body.dataset.clientMounts;
        delete document.body.dataset.clientFilesystem;
        setServerPathsAreLocal(false);
    });

    it('spells an untranslated Windows path with the separator the shell expects', () => {
        tableWith('<tr class="media-row" id="pressed" data-file-path="F:/Youtube/Anime/S01E01.mp4"></tr>');

        expect(dragPathsFor(document.getElementById('pressed')).paths)
            .toEqual(['F:\\Youtube\\Anime\\S01E01.mp4']);
    });

    it('translates folder rows too, so dragging a directory out works', () => {
        withMounts({'z:': '/srv/library/media'});
        tableWith('<tr class="folder-row" id="pressed" data-path="/srv/library/media/Series/ANIME"></tr>');

        expect(dragPathsFor(document.getElementById('pressed')).paths).toEqual(['z:\\Series\\ANIME']);
    });

    /**
     * The Linux window runs on the server's machine. A `Z:` mount written for a Windows
     * desktop once reached its drag as `Z:\Series\…`, a path Dolphin cannot find.
     */
    it('drags the server path from a window that opens server paths as they are', () => {
        withMounts({'Z:': '/srv/library/media'});
        setServerPathsAreLocal(true);
        tableWith('<tr class="media-row" id="pressed" data-file-path="/srv/library/media/Series/a b.mkv"></tr>');

        expect(dragPathsFor(document.getElementById('pressed')).paths)
            .toEqual(['/srv/library/media/Series/a b.mkv']);
    });
});

describe('dragPathsFor', () => {
    /** Explorer's rule: an unselected row drags only itself. */
    it('drags just the pressed row when it is not part of the selection', () => {
        tableWith(`
            <tr class="media-row is-selected" data-file-path="C:\\a.mkv"></tr>
            <tr class="media-row" id="pressed" data-file-path="C:\\b.mkv"></tr>
        `);

        const row = document.getElementById('pressed');

        expect(dragPathsFor(row).paths).toEqual(['C:\\b.mkv']);
    });

    it('drags the whole selection when the pressed row is part of it', () => {
        tableWith(`
            <tr class="media-row is-selected" data-file-path="C:\\a.mkv"></tr>
            <tr class="media-row" data-file-path="C:\\skipped.mkv"></tr>
            <tr class="media-row is-selected" id="pressed" data-file-path="C:\\b.mkv"></tr>
        `);

        expect(dragPathsFor(document.getElementById('pressed')).paths).toEqual(['C:\\a.mkv', 'C:\\b.mkv']);
    });

    /**
     * Folders are first-class drag payloads - the OS formats carry directories, so dropping
     * one on Explorer moves the whole tree. They carry `data-path`, not `data-file-path`.
     */
    it('carries folder rows, which name their path differently', () => {
        tableWith(`
            <tr class="folder-row is-selected" id="pressed" data-path="C:\\Season 01"></tr>
            <tr class="media-row is-selected" data-file-path="C:\\a.mkv"></tr>
        `);

        expect(dragPathsFor(document.getElementById('pressed')).paths).toEqual(['C:\\Season 01', 'C:\\a.mkv']);
    });

    it('has nothing to drag from a row with no path', () => {
        tableWith('<tr class="media-row" id="pressed"></tr>');

        expect(dragPathsFor(document.getElementById('pressed')).paths).toEqual([]);
    });

    it('never repeats a path', () => {
        tableWith(`
            <tr class="media-row is-selected" data-file-path="C:\\a.mkv"></tr>
            <tr class="media-row is-selected" id="pressed" data-file-path="C:\\a.mkv"></tr>
        `);

        expect(dragPathsFor(document.getElementById('pressed')).paths).toEqual(['C:\\a.mkv']);
    });

    /**
     * SELECTING A FOLDER CHECKS ITS FILES TOO, AND THE DRAG MUST NOT CARRY BOTH.
     *
     * `selectFolder()` materializes a folder's loaded descendant rows into the selection - right
     * for the checkbox UI, wrong for a drag. The OS formats carry a directory as ONE item that
     * brings its whole tree, so listing the children beside it hands the drop target the folder
     * and loose copies of everything in it.
     */
    it('drops rows that a dragged folder already carries', () => {
        tableWith(`
            <tr class="folder-row is-selected" id="pressed" data-path="/media/Shows/Season 01"></tr>
            <tr class="media-row is-selected" data-row-id="7" data-file-path="/media/Shows/Season 01/a.mkv"></tr>
            <tr class="media-row is-selected" data-row-id="8" data-file-path="/media/Shows/Season 01/nested/b.mkv"></tr>
            <tr class="media-row is-selected" data-row-id="9" data-file-path="/media/Shows/loose.mkv"></tr>
        `);

        expect(dragPathsFor(document.getElementById('pressed')).paths)
            .toEqual(['/media/Shows/Season 01', '/media/Shows/loose.mkv']);
    });

    /** A folder inside a dragged folder is carried by it too. */
    it('drops nested folders that a dragged folder already carries', () => {
        tableWith(`
            <tr class="folder-row is-selected" id="pressed" data-path="/media/Shows"></tr>
            <tr class="folder-row is-selected" data-path="/media/Shows/Season 01"></tr>
            <tr class="folder-row is-selected" data-path="/media/Movies"></tr>
        `);

        expect(dragPathsFor(document.getElementById('pressed')).paths)
            .toEqual(['/media/Shows', '/media/Movies']);
    });

    /**
     * A near-miss must not fold: `Season 011` starts with the same characters as
     * `Season 01` and is a different folder entirely.
     */
    it('does not treat a name that merely starts the same as being inside', () => {
        tableWith(`
            <tr class="folder-row is-selected" id="pressed" data-path="/media/Season 01"></tr>
            <tr class="media-row is-selected" data-row-id="7" data-file-path="/media/Season 011/a.mkv"></tr>
        `);

        expect(dragPathsFor(document.getElementById('pressed')).paths)
            .toEqual(['/media/Season 01', '/media/Season 011/a.mkv']);
    });

    /** And the fold has to survive a back-slashed spelling - see comparablePath(). */
    it('folds a back-slashed row into its folder as well', () => {
        tableWith(`
            <tr class="folder-row is-selected" id="pressed" data-path="D:\\Shows\\Season 01"></tr>
            <tr class="media-row is-selected" data-row-id="7" data-file-path="D:\\Shows\\Season 01\\a.mkv"></tr>
        `);

        expect(dragPathsFor(document.getElementById('pressed')).paths).toEqual(['D:\\Shows\\Season 01']);
    });
});

/**
 * THE DRAG CARRIES THE SELECTION IN THE MODEL, NOT THE ROWS ON SCREEN.
 *
 * Virtual scroll keeps about three pages of rows in the DOM, and a drag that read the checked
 * rows carried those and dropped the rest without a word. The drag has to start while the
 * button is held, so it cannot ask the server for a path the page lacks. It refuses instead.
 */
describe('dragging a selection larger than the rows on screen', () => {
    function dragFrom(id) {
        return dragFromRow(document.getElementById(id));
    }

    it('carries every selected file whose path the model holds', () => {
        tableWith('<tr class="media-row is-selected" id="pressed" data-row-id="1" data-file-path="C:/on-screen.mkv"></tr>');
        for (let id = 2; id <= 2404; id++) {
            selectFile(id, `C:/off-screen/${id}.mkv`);
        }

        const {paths, refusal} = dragPathsFor(document.getElementById('pressed'));

        expect(refusal).toBe('');
        expect(paths).toHaveLength(2404);
        expect(paths).toContain('C:\\off-screen\\2404.mkv');
    });

    /** The mark a drop back into the app reads carries the off-screen ids too. */
    it('marks every carried file for a drop back into the app', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith('<tr class="media-row is-selected" id="pressed" data-row-id="1" data-file-path="/media/a.mkv"></tr>');
        selectFile(2, '/media/off-screen.mkv');
        appState.selectedFolderPaths.add('/media/Show');

        dragFrom('pressed');

        expect(JSON.parse(shell.calls[0].args.internal)).toEqual({
            origin: window.location.origin,
            fileIds: [1, 2],
            folderPaths: ['/media/Show'],
        });
    });

    /**
     * NEVER A PARTIAL SET. After select all, most ids arrive from the server with no path, and
     * there is no time to ask for them while the button is held. The drag is refused, and the
     * toast names the gesture that can carry the whole selection.
     */
    it('refuses a selection holding ids with no known path, and says what works', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith('<tr class="media-row is-selected" id="pressed" data-row-id="1" data-file-path="C:/a.mkv"></tr>');
        selectFile(2);
        selectFile(3);

        const event = dragFrom('pressed');

        expect(shell.calls, 'no drag carrying the known file alone').toEqual([]);
        expect(event.defaultPrevented, 'the browser does not start its own drag of the row').toBe(true);
        expect(toast.error).toHaveBeenCalledWith(
            '2 files in the selection are not loaded in the table, so nothing was dragged. Use Ctrl+C or '
            + 'Ctrl+X to copy or move the whole selection.',
        );
        expect([...appState.selectedRowIds], 'the refusal keeps the selection').toEqual([1, 2, 3]);
    });

    it('refuses a selection past the cap', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith('<tr class="media-row is-selected" id="pressed" data-row-id="1" data-file-path="C:/a.mkv"></tr>');
        for (let id = 2; id <= 10001; id++) {
            selectFile(id, `C:/f/${id}.mkv`);
        }

        dragFrom('pressed');

        expect(shell.calls).toEqual([]);
        expect(toast.error).toHaveBeenCalledWith(
            'The selection has 10,001 files, more than the 10,000 a drag carries, so nothing was dragged. '
            + 'Select fewer files.',
        );
    });

    /** Explorer's rule holds however large the selection: an unchecked row drags alone. */
    it('drags only an unchecked row, even beside a selection with unknown paths', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith(`
            <tr class="media-row is-selected" data-row-id="1" data-file-path="C:/a.mkv"></tr>
            <tr class="media-row" id="pressed" data-row-id="5" data-file-path="C:/lone.mkv"></tr>
        `);
        selectFile(2);
        appState.selectAllMatching = false;

        dragFrom('pressed');

        expect(shell.calls[0].command).toBe('start_native_drag');
        expect(shell.calls[0].args.paths).toEqual(['C:\\lone.mkv']);
        expect(toast.error).not.toHaveBeenCalled();
    });

    /** A Shift range stores the paths `/ui/media/ids-in-range` returns, so it drags whole. */
    it('drags a folded selection of folders and loose files from the model', () => {
        tableWith('<tr class="folder-row is-selected" id="pressed" data-path="/media/Shows"></tr>');
        appState.selectedFolderPaths.add('/media/Shows/Season 01');
        selectFile(7, '/media/Shows/Season 01/a.mkv');
        selectFile(8, '/media/Movies/b.mkv');

        expect(dragPathsFor(document.getElementById('pressed')).paths)
            .toEqual(['/media/Shows', '/media/Movies/b.mkv']);
    });
});

describe('startNativeDrag', () => {
    it('asks the shell for a real OS drag, carrying the paths as they are', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        await startNativeDrag(['C:\\a.mkv', 'C:\\b.mkv'], 'left');

        expect(shell.calls).toHaveLength(1);
        const {command, args} = shell.calls[0];
        // Our own command, not `plugin:drag|start_drag`. The plugin canonicalized every path,
        // which made a network path unresolvable and then unwrapped the failure. Closing the
        // window. Going back to it reintroduces that; see DESKTOP.md "Drag out".
        expect(command).toBe('start_native_drag');
        expect(args.paths).toEqual(['C:\\a.mkv', 'C:\\b.mkv']);
    });

    /**
     * WHICH EFFECTS THE DROP TARGET IS OFFERED IS DECIDED BY THIS ONE WORD, and one of the
     * two answers lets Explorer relocate a real library file. The shell reads it as a
     * `DragButton` with no serde default, deliberately. See the on the constants.
     */
    it('says which button started the drag, because that is what permits a move', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        await startNativeDrag(['C:\\a.mkv'], 'left');
        expect(shell.calls[0].args.button).toBe('left');

        await startNativeDrag(['C:\\a.mkv'], 'right');
        expect(shell.calls[1].args.button).toBe('right');
    });

    /**
     * REFUSED HERE RATHER THAN LEFT TO serde, because the two failures look nothing alike. A
     * button Rust cannot deserialize fails during argument deserialization. No drag image, no
     * cursor change, nothing logged, a gesture that is merely inert. That symptom cost a day
     * once already (the `onEvent` channel); throwing makes it a toast instead.
     */
    it('refuses a drag that does not name a button it recognizes', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        for (const bad of [undefined, null, '', 'Right', 'middle', 2]) {
            await expect(
                startNativeDrag(['C:\\a.mkv'], /** @type {any} */ (bad)),
                `"${String(bad)}" must not reach the command`,
            ).rejects.toThrow(/which button/i);
        }

        expect(shell.calls, 'nothing may be dispatched without a button').toEqual([]);
    });

    it('does nothing with an empty set, or in a browser', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        await startNativeDrag([], 'left');
        expect(shell.calls).toEqual([]);

        installDesktopShell(null);
        await expect(startNativeDrag(['C:\\a.mkv'], 'left')).resolves.toBeUndefined();
    });

    /**
     * `on_event` IS `Channel<DragOutcome>`, NOT AN OPTION. Omitting it fails during argument
     * deserialization, before any drag code runs. So the invoke rejects, nothing is drawn,
     * nothing is logged, and the gesture is merely inert. Shipped without it once already; this
     * is the assertion that would have caught it. It is still mandatory now that we own the
     * command, because the drag outlives the invoke and this is the only way back.
     */
    it('supplies the reply channel the command requires', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        await startNativeDrag(['C:\\a.mkv'], 'left');

        expect(shell.calls[0].args.onEvent, 'the command refuses the call without it').toBeTruthy();
        expect(shell.calls[0].args.onEvent.toJSON()).toMatch(/^__CHANNEL__:/);
    });

    it('reports how the drag ended', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        const seen = [];

        await startNativeDrag(['C:\\a.mkv'], 'left', null, (outcome) => seen.push(outcome));
        shell.calls[0].args.onEvent.onmessage({outcome: 'dropped'});

        expect(seen).toEqual([{outcome: 'dropped'}]);
    });

    /**
     * jsdom has no 2D context, which is the branch a packaged webview never takes, and
     * exactly why it is worth pinning. The plugin this replaced REQUIRED an image and refused
     * the whole gesture without one; a badge is decoration and must degrade to nothing.
     */
    it('starts the drag even when no badge can be drawn', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);

        await startNativeDrag(['C:\\a.mkv'], 'left');

        expect(shell.calls).toHaveLength(1);
        expect(shell.calls[0].args.badge, 'null, and the drag still goes').toBeNull();
    });

    /**
     * The badge is the logo's slate square. Windows and Linux show the file count on it, and
     * macOS, which counts the files on the drag itself, shows a page instead.
     */
    describe('the badge', () => {
        /** @type {{fills: string[], texts: string[]}} */
        let drawn;

        beforeEach(() => {
            drawn = {fills: [], texts: []};
            const pen = {
                fillStyle: '',
                font: '',
                textAlign: '',
                textBaseline: '',
                beginPath() {},
                moveTo() {},
                lineTo() {},
                closePath() {},
                roundRect() {},
                fill() { drawn.fills.push(String(pen.fillStyle)); },
                fillRect() { drawn.fills.push(String(pen.fillStyle)); },
                fillText(/** @type {string} */ text) { drawn.texts.push(text); },
                getImageData: () => ({data: new Uint8ClampedArray(64 * 64 * 4)}),
            };
            vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(/** @type {any} */ (pen));
        });

        afterEach(() => {
            vi.restoreAllMocks();
            setDragPlatform('');
        });

        it('draws the count on the slate square outside macOS', async () => {
            const shell = fakeShell();
            installDesktopShell(shell);
            setDragPlatform('windows');

            await startNativeDrag(['C:\a.mkv', 'C:\b.mkv', 'C:\c.mkv'], 'left');

            expect(drawn.fills[0]).toBe('#39424c');
            expect(drawn.texts).toEqual(['3']);
            expect(shell.calls[0].args.badge.width).toBe(64);
        });

        it('draws a page rather than the count on macOS', async () => {
            const shell = fakeShell();
            installDesktopShell(shell);
            setDragPlatform('macos');

            await startNativeDrag(['/a.mkv', '/b.mkv'], 'left');

            expect(drawn.fills[0]).toBe('#39424c');
            expect(drawn.texts).toEqual([]);
            expect(drawn.fills).toContain('#ffffff');
        });
    });

    /** Some webviews expose the internals but not the class; the wire contract is the same. */
    it('falls back to the internals when core.Channel is missing', async () => {
        const shell = fakeShell();
        delete shell.core.Channel;
        const handlers = [];
        globalThis.__TAURI_INTERNALS__ = {
            transformCallback: (fn) => {
                handlers.push(fn);

                return 42;
            },
        };
        installDesktopShell(shell);
        const seen = [];

        await startNativeDrag(['C:\\a.mkv'], 'left', null, (outcome) => seen.push(outcome));

        expect(shell.calls[0].args.onEvent.toJSON()).toBe('__CHANNEL__:42');
        handlers[0]({message: {outcome: 'canceled'}});
        expect(seen).toEqual([{outcome: 'canceled'}]);

        delete globalThis.__TAURI_INTERNALS__;
    });

    it('rejects, rather than calling a command that will refuse it, with no channel at all', async () => {
        const shell = fakeShell();
        delete shell.core.Channel;
        installDesktopShell(shell);

        await expect(startNativeDrag(['C:\\a.mkv'], 'left')).rejects.toThrow(/reply channel/i);
        expect(shell.calls, 'no point invoking a command that cannot deserialize').toEqual([]);
    });
});

/**
 * THE TESTS BELOW THIS BLOCK CANNOT SEE THIS FAILURE. They dispatch `dragstart` directly,
 * which jsdom performs on any element, but a real browser never fires it on a canvas that is
 * not draggable. Without the arming, the gesture began no drag. Assert the browser would have
 * fired the event, not only that the handler is right once it does.
 */
describe('arming the canvas for the drag', () => {
    /** @param {Element} el */
    function press(el) {
        aim(el).dispatchEvent(new Event('mousedown', {bubbles: true}));
    }

    const canvas = () => document.getElementById('grid-canvas');

    it('makes the canvas draggable for a press on a file row', () => {
        installDesktopShell(fakeShell());
        tableWith('<tr class="media-row" id="pressed" data-file-path="C:\\a.mkv"><td id="cell">a</td></tr>');

        expect(canvas().getAttribute('draggable')).toBe(null);

        press(document.getElementById('cell'));

        expect(canvas().getAttribute('draggable')).toBe('true');
    });

    it('makes it draggable for a folder row too', () => {
        installDesktopShell(fakeShell());
        tableWith('<tr class="folder-row" id="pressed" data-path="C:\\dir"><td id="cell">d</td></tr>');

        press(document.getElementById('cell'));

        expect(canvas().getAttribute('draggable')).toBe('true');
    });

    it('disarms when a press on the canvas lands on no row', () => {
        installDesktopShell(fakeShell());
        tableWith('<tr class="media-row" id="pressed" data-file-path="C:\\a.mkv"></tr>');

        press(document.getElementById('pressed'));
        grid.aimed = null;
        canvas().dispatchEvent(new Event('mousedown', {bubbles: true}));

        expect(canvas().getAttribute('draggable')).toBe(null);
    });

    it('disarms when the press lands outside the table', () => {
        installDesktopShell(fakeShell());
        tableWith('<tr class="media-row" id="pressed" data-file-path="C:\\a.mkv"></tr>');
        const outside = document.createElement('div');
        document.body.appendChild(outside);

        press(document.getElementById('pressed'));
        press(outside);

        expect(canvas().getAttribute('draggable')).toBe(null);
    });

    it('arms nothing in a browser tab', () => {
        installDesktopShell(null);
        tableWith('<tr class="media-row" id="pressed" data-file-path="C:\\a.mkv"></tr>');

        press(document.getElementById('pressed'));

        expect(canvas().getAttribute('draggable')).toBe(null);
    });
});

describe('the drag-out listener', () => {
    it('takes the gesture over from the browser on a media row', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith('<tr class="media-row" id="pressed" data-file-path="C:\\a.mkv"></tr>');

        const event = dragFromRow(document.getElementById('pressed'));

        expect(event.defaultPrevented, 'the HTML5 drag must be replaced, not raced').toBe(true);
        expect(shell.calls[0].command).toBe('start_native_drag');
    });

    /**
     * THE CASE THAT USED TO CLOSE THE WINDOW.
     *
     * A path the OS cannot resolve. A network share the plugin had mangled into a verbatim
     * `\\?\UNC\…` spelling, a file deleted since the page rendered it. Reached an `.unwrap()`
     * and ended the process: no message, no log, no event-log entry. It now comes back on the
     * channel as `failed`, and the ONLY thing that makes that visible to a user is this toast.
     * Silence here would be the old symptom with a different cause.
     */
    it('reports a failed drag instead of letting it disappear', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith('<tr class="media-row" id="pressed" data-file-path="C:\\a.mkv"></tr>');

        dragFromRow(document.getElementById('pressed'));
        await Promise.resolve();

        shell.calls[0].args.onEvent.onmessage({
            outcome: 'failed',
            detail: 'Windows could not find T:\\Series\\ep.mkv to drag it.',
        });

        expect(toast.error).toHaveBeenCalledWith(
            'Windows could not find T:\\Series\\ep.mkv to drag it.',
        );
    });

    /**
     * And the two outcomes that are NOT failures stay silent. Canceling is what pressing
     * Escape does, and dropping is the happy path. A toast on either would fire on a gesture
     * people make dozens of times an hour.
     */
    it('says nothing when the drag was canceled or completed', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith('<tr class="media-row" id="pressed" data-file-path="C:\\a.mkv"></tr>');

        dragFromRow(document.getElementById('pressed'));
        await Promise.resolve();

        shell.calls[0].args.onEvent.onmessage({outcome: 'canceled'});
        shell.calls[0].args.onEvent.onmessage({outcome: 'dropped'});

        expect(toast.error).not.toHaveBeenCalled();
        // `dropped` is a COPY or a link. The originals are untouched and the library is
        // still right about them. Only `moved` is worth a word, or the notice fires on the
        // ordinary gesture and stops meaning anything.
        expect(toast.info).not.toHaveBeenCalled();
    });

    /**
     * THE OTHER HALF OF THE MOVE STORY. A drop target that answered MOVE has already
     * relocated the files; every row describing them now points at a path that is not there,
     * and re-running the table query would just re-read the same stale rows. The app cannot fix
     * this by itself, so the one thing it owes the user is saying so.
     */
    it('says the library is now stale when the drop target moved the files', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith('<tr class="media-row" id="pressed" data-file-path="C:\\a.mkv"></tr>');

        dragFromRow(document.getElementById('pressed'));
        await Promise.resolve();

        shell.calls[0].args.onEvent.onmessage({outcome: 'moved'});

        expect(toast.info).toHaveBeenCalledWith(
            'That file was moved out of its folder. Run Scan & Update so the library catches up.',
            {placement: 'stack'},
        );
    });

    /**
     * AND THE ROW HAS TO STOP SHOWING THE FILE AS PRESENT. Whether a file exists is computed
     * when the row is rendered, so re-asking the same query is enough to get the missing marker
     * but nothing re-asks on its own, and production reported having to re-navigate the folder
     * by hand to see it. A sentence about a row that still looks fine is half an answer.
     */
    it('re-asks the server for the rows it just watched leave', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith('<tr class="media-row" id="pressed" data-file-path="C:\\a.mkv"></tr>');

        dragFromRow(document.getElementById('pressed'));
        await Promise.resolve();

        shell.calls[0].args.onEvent.onmessage({outcome: 'moved'});

        expect(refreshMediaTable).toHaveBeenCalledWith('drag-moved');
    });

    /**
     * WebKitGTK keeps extending its text selection until the native drag takes the pointer,
     * after `dragstart` has cleared it once, so the end of the drag clears it again.
     */
    it('leaves no text selection behind once the drag ends', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith('<tr class="media-row" id="pressed" data-file-path="/srv/a.mkv"><td>a.mkv</td></tr>');

        const row = document.getElementById('pressed');
        dragFromRow(row);
        await Promise.resolve();
        document.getSelection().selectAllChildren(row);

        shell.calls[0].args.onEvent.onmessage({outcome: 'dropped'});

        expect(document.getSelection().rangeCount).toBe(0);
    });

    /** And NOT for a copy. The originals never left, so the rows are still right. */
    it('leaves the table alone when the drop only copied', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith('<tr class="media-row" id="pressed" data-file-path="C:\\a.mkv"></tr>');

        dragFromRow(document.getElementById('pressed'));
        await Promise.resolve();

        shell.calls[0].args.onEvent.onmessage({outcome: 'dropped'});
        shell.calls[0].args.onEvent.onmessage({outcome: 'canceled'});

        expect(refreshMediaTable).not.toHaveBeenCalled();
    });

    /** And it counts, because "that file" for eleven of them reads as a different event. */
    it('counts the files it says were moved', async () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        tableWith(`
            <tr class="media-row is-selected" id="pressed" data-file-path="C:\\a.mkv"></tr>
            <tr class="media-row is-selected" data-file-path="C:\\b.mkv"></tr>
        `);

        dragFromRow(document.getElementById('pressed'));
        await Promise.resolve();

        shell.calls[0].args.onEvent.onmessage({outcome: 'moved'});

        expect(toast.info).toHaveBeenCalledWith(
            'Those 2 files were moved out of their folders. Run Scan & Update so the library '
            + 'catches up.',
            {placement: 'stack'},
        );
    });

    /**
     * The whole reason the native drop handler is disabled: twelve modules use HTML5
     * drag-and-drop inside the page. A dragstart anywhere but an armed canvas must be left
     * alone.
     */
    it('leaves every other drag on the page alone', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        document.body.innerHTML = '<div id="builder"><div id="chip" draggable="true"></div></div>';

        const event = new Event('dragstart', {bubbles: true, cancelable: true});
        document.getElementById('chip').dispatchEvent(event);

        expect(event.defaultPrevented).toBe(false);
        expect(shell.calls).toEqual([]);
    });
});

/**
 * THE SECONDARY BUTTON IS THE ONLY WAY WINDOWS WILL ASK "MOVE OR COPY?".
 *
 * A drop target acts the instant the button comes up, so there is no moment in which the app
 * could put a dialog in between, which is why drag-OUT cannot have the popover drag-IN has.
 * What Windows does offer is its own "Copy here / Move here / Create shortcuts here / Cancel"
 * menu on a secondary-button drop, and it offers it only when the source permitted MOVE.
 *
 * None of this can ride on `dragstart`, which never fires for the secondary button. The
 * gesture is assembled here out of raw mouse events, so these tests are the only thing standing
 * over it.
 */
describe('the right drag, which is the only gesture that may move files', () => {
    const FAR = 40;

    function press(el, button = 2, buttons = 2) {
        aim(el).dispatchEvent(new MouseEvent('mousedown', {
            bubbles: true, cancelable: true, button, buttons, clientX: 100, clientY: 100,
        }));
    }

    function moveTo(x, y, buttons = 2) {
        document.dispatchEvent(new MouseEvent('mousemove', {
            bubbles: true, cancelable: true, buttons, clientX: x, clientY: y,
        }));
    }

    function contextMenu(el) {
        const event = new MouseEvent('contextmenu', {bubbles: true, cancelable: true});
        aim(el).dispatchEvent(event);

        return event;
    }

    function oneRow() {
        tableWith('<tr class="media-row" id="pressed" data-file-path="C:\a.mkv"><td id="cell">a</td></tr>');

        return document.getElementById('cell');
    }

    /**
     * WebKitGTK sends the menu between the press and the first move. The menu is open by then,
     * so a drag starting under it would leave the menu standing over the drop.
     */
    it('leaves a press alone once the context menu has opened on it', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        const cell = oneRow();

        press(cell);
        const menu = contextMenu(cell);
        moveTo(100 + FAR, 100);

        expect(menu.defaultPrevented, 'the menu is what this press becomes').toBe(false);
        expect(shell.calls).toEqual([]);
    });

    it('starts a drag that permits a move once the pointer has traveled', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        const cell = oneRow();

        press(cell);
        moveTo(100 + FAR, 100);

        expect(shell.calls).toHaveLength(1);
        expect(shell.calls[0].command).toBe('start_native_drag');
        expect(shell.calls[0].args.button, 'this is what puts MOVE on the shell menu').toBe('right');
        expect(shell.calls[0].args.paths).toEqual(['C:\a.mkv']);
    });

    /**
     * WITHOUT THE THRESHOLD EVERY RIGHT-CLICK IS A DRAG, and the context menu, which is how
     * nearly everything in this table is operated. Becomes unreachable. A press that has not
     * moved is a click, and it must reach the menu untouched.
     */
    it('leaves an ordinary right-click alone, menu and all', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        const cell = oneRow();

        press(cell);
        moveTo(102, 101);

        expect(shell.calls, 'a two-pixel wobble is a click, not a drag').toEqual([]);
        expect(contextMenu(cell).defaultPrevented, 'the menu still opens').toBe(false);
    });

    /**
     * Windows raises the context menu on RELEASE, so a press that became a drag would open
     * the menu the moment the drop finished. Over whatever the user just dropped onto.
     */
    it('swallows the context menu that would follow the drag', () => {
        installDesktopShell(fakeShell());
        const cell = oneRow();

        press(cell);
        moveTo(100 + FAR, 100);

        const event = contextMenu(cell);
        expect(event.defaultPrevented, 'no menu after a drag').toBe(true);
    });

    /**
     * AND THE CLAIM MUST NOT OUTLIVE ITS GESTURE. A flag left standing eats the user's NEXT
     * right-click, which presents as the context menu randomly refusing to open. Far worse
     * than the surplus menu it was added to suppress.
     */
    it('gives the menu back on the very next press', () => {
        installDesktopShell(fakeShell());
        const cell = oneRow();

        press(cell);
        moveTo(100 + FAR, 100);

        // The user right-clicks again, this time without dragging.
        press(cell);

        expect(contextMenu(cell).defaultPrevented, 'a fresh press is a fresh gesture').toBe(false);
    });

    /** A release this listener never saw, a menu or another window took it, is not a drag. */
    it('abandons the pending drag when the button is no longer held', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        const cell = oneRow();

        press(cell);
        moveTo(100 + FAR, 100, 0);

        expect(shell.calls).toEqual([]);
    });

    /**
     * The primary button has its own path, through `dragstart`; this one must not double it.
     *
     * THE SECOND HALF IS WHAT MAKES THIS TEST MEAN ANYTHING, and it was added because a
     * mutation escaped without it. Two guards refuse a primary drag. The press check here and
     * the "is the secondary button still held" check on the move. So with only the plain case
     * below, DELETING the press check still passed: the move check turned it away instead.
     * Holding BOTH buttons satisfies the move check, which leaves the press check as the only
     * thing standing between a PRIMARY press and the shell's Move menu.
     */
    it('ignores the primary button entirely', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        const cell = oneRow();

        press(cell, 0, 1);
        moveTo(100 + FAR, 100, 1);

        expect(shell.calls, 'a left drag is the browser\'s to hand over').toEqual([]);

        press(cell, 0, 1 | 2);
        moveTo(100 + FAR, 100, 1 | 2);

        expect(shell.calls, 'a primary press must never start the gesture that can move')
            .toEqual([]);
    });

    it('ignores a right drag that did not start on a row', () => {
        const shell = fakeShell();
        installDesktopShell(shell);
        oneRow();
        const outside = document.createElement('div');
        document.body.appendChild(outside);

        press(outside);
        moveTo(100 + FAR, 100);

        expect(shell.calls).toEqual([]);
    });

    it('does nothing at all in a browser tab', () => {
        installDesktopShell(null);
        const cell = oneRow();

        press(cell);
        moveTo(100 + FAR, 100);

        expect(contextMenu(cell).defaultPrevented, 'the page keeps its own menu').toBe(false);
    });
});

/**
 * Explorer's rule, and the two owner-reported bugs it sits between: the drag used to carry
 * one file while the table went on showing a completely different row as selected (fixed by
 * dropping the old selection), and then the fix itself CHECKED the dragged row's multi-select
 * checkbox (2026-08-27), which no press on a row is supposed to do.
 */
describe('a drag highlights the dragged row without checking it', () => {
    function rows() {
        tableWith(
            '<tr class="media-row" id="checked" data-row-id="11" data-file-path="C:/a.mkv">'
            + '<td><input type="checkbox" class="row-select-cb"></td>'
            + '<td id="checked-cell">a</td></tr>'
            + '<tr class="media-row" id="other" data-row-id="22" data-file-path="C:/b.mkv">'
            + '<td><input type="checkbox" class="row-select-cb"></td>'
            + '<td id="other-cell">b</td></tr>',
        );
    }

    /** @param {string} id */
    function dragFrom(id) {
        dragFromRow(document.getElementById(id));
    }

    beforeEach(() => {
        appState.selectedRowIds.clear();
        appState.selectedFolderPaths.clear();
        appState.selectedFileIdToPath.clear();
        appState.selectAllMatching = false;
    });

    it('drops whatever was checked before, and checks nothing in its place', () => {
        installDesktopShell(fakeShell());
        rows();
        // Something else was selected a minute ago and is still lit.
        appState.selectedRowIds.add(11);
        applyModelToDom();

        dragFrom('other-cell');

        expect([...appState.selectedRowIds], 'the drag checks nothing at all, the row that was checked included').toEqual([]);
    });

    /**
     * THE ACTUAL COMPLAINT. The focus is the pointer highlight (row-focus.js); a check mark is
     * multi-select truth. A press to drag is not a check, so exactly one of the two may happen.
     */
    it('highlights the dragged row instead of checking it', () => {
        installDesktopShell(fakeShell());
        rows();

        dragFrom('other-cell');

        expect(getFocusedKey(), 'the dragged row is highlighted').toBe('22');
        expect(appState.selectedRowIds.has(22), 'and is not checked').toBe(false);
    });

    /**
     * The other half of the rule: dragging one of five checked rows drags all five, so the
     * selection must survive untouched. `dragPathsFor` reads the same distinction.
     */
    it('leaves a multi-row selection alone when the drag starts inside it', () => {
        installDesktopShell(fakeShell());
        rows();
        appState.selectedRowIds.add(11);
        appState.selectedRowIds.add(22);
        applyModelToDom();

        dragFrom('checked-cell');

        expect([...appState.selectedRowIds].sort()).toEqual([11, 22]);
        expect(getFocusedKey(), 'a drag inside the selection changes nothing, highlight included').toBe('');
    });

    /**
     * A browser tab must not have its selection rearranged by a gesture the shell is not
     * there to complete.
     */
    it('does nothing at all in a browser tab', () => {
        installDesktopShell(null);
        rows();
        appState.selectedRowIds.add(11);

        dragFrom('other-cell');

        expect([...appState.selectedRowIds]).toEqual([11]);
    });
});
