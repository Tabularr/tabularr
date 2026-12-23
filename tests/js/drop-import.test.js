/**
 * The page half of drag-in: where a dropped file lands and what it costs to be wrong.
 *
 * Mirrors: web/assets/js/app/drop-import.js (and desktop/src/drop_in.rs, which sends the
 * stream these tests replay).
 *
 * The hit-testing and the coordinate conversion are the two places a mistake is invisible:
 * both produce a plausible answer rather than an error. The wrong folder highlighted, and
 * then the files imported into it.
 *
 * The rows are written as `tr` rows and stand for the canvas grid's rows: the grid's hit test
 * names the row the cursor is over, and a copy of a row is that `tr` (see
 * support/grid-row-copies-fixture.js). drop-import-grid.test.js covers the grid's own rows.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/toast', () => ({
    toast: {error: vi.fn(), success: vi.fn(), info: vi.fn()},
}));
vi.mock('app/confirm', () => ({confirmAsk: vi.fn()}));
vi.mock('app/csrf', () => ({postJson: vi.fn(), csrfToken: () => 'token'}));
vi.mock('app/filters', () => ({refreshMediaTable: vi.fn()}));
vi.mock('app/grid-row-element', () => import('./support/grid-row-copies-fixture.js'));

/** @type {any} */
let grid = null;
vi.mock('app/media-grid', () => ({getMediaGrid: () => grid, onMediaGrid: () => () => {}}));

import {GridStore} from '../../web/assets/js/app/grid-store.js';

import {confirmAsk} from 'app/confirm';
import {postJson} from 'app/csrf';
import {refreshMediaTable} from 'app/filters';
import {toast} from 'app/toast';

import {
    applyDropHighlight,
    autoScrollStep,
    clearDropHighlight,
    importPathsInto,
    installDropImport,
    internalMark,
    resetDropImportForTests,
    resolveDropTarget,
    toCssPixels,
    watchImportJob,
} from 'app/drop-import';

/**
 * A stand-in for `window.__TAURI__`, capturing the four listeners the module installs.
 *
 * @param {string} [label] The window this shell says it is. Omitted, it says nothing. A
 * webview that cannot name itself, which is the degraded case.
 */
function fakeShell(label = '') {
    const listeners = new Map();
    const targets = new Map();

    return {
        listeners,
        targets,
        core: {invoke: () => Promise.resolve(null)},
        event: {
            listen: (name, handler, options) => {
                listeners.set(name, handler);
                targets.set(name, options?.target);

                return Promise.resolve(() => {});
            },
        },
        webviewWindow: {getCurrentWebviewWindow: () => ({label})},
    };
}

/** The Media Table, reduced to the two things a drop target is read from, and its grid. */
function mediaTable(rowsHtml = '', currentPath = 'F:/Media/Movies') {
    document.body.innerHTML = `
        <div class="path-nav-input-wrap" id="path-nav-input-wrap">
            <input id="path-nav-input" value="${currentPath}">
        </div>
        <section id="media-table-wrapper">
            <div class="virtual-table-shell"><canvas id="grid-canvas"></canvas><table><tbody>${rowsHtml}</tbody></table></div>
        </section>`;
    grid = {
        canvas: document.getElementById('grid-canvas'),
        store: new GridStore(() => {}),
        aimed: null,
        hitAt() {
            const row = this.aimed;
            if (!row) {
                return null;
            }
            return row.classList.contains('folder-row')
                ? {row: {kind: 'folder', id: row.dataset.path, attrs: {path: row.dataset.path}}}
                : {row: {kind: 'file', id: Number(row.dataset.rowId), attrs: {}}};
        },
    };
}

/** jsdom has no layout, so the hit test is the one thing that has to be supplied. */
function cursorOver(element) {
    const row = element?.closest?.('tr.media-row, tr.folder-row') ?? null;
    if (grid !== null) {
        grid.aimed = row;
    }
    document.elementFromPoint = vi.fn(() => (row && grid !== null ? grid.canvas : element));
}

/** @param {object} payload */
function jsonResponse(payload, status = 200) {
    return Promise.resolve({
        ok: status >= 200 && status < 300,
        status,
        json: () => Promise.resolve(payload),
    });
}

/**
 * Renders a captured confirm through the real module and reads its footer, as label and role
 * class in order.
 *
 * @param {object} options what the module passed to the mocked `confirmAsk`
 * @returns {Promise<string[][]>}
 */
async function confirmFooter(options) {
    const actual = await vi.importActual('app/confirm');
    const answer = actual.confirmAsk(options);
    const row = [...document.querySelectorAll('.confirm-dialog__footer .btn')]
        .map((btn) => [btn.textContent.trim(), [...btn.classList].find((c) => c.startsWith('btn--'))]);
    document.querySelector('.confirm-dialog__cancel').click();
    await answer;
    document.querySelectorAll('.confirm-backdrop').forEach((el) => el.remove());

    return row;
}

beforeEach(() => {
    resetDropImportForTests();
    vi.clearAllMocks();
    grid = null;
    document.body.innerHTML = '';
    document.elementFromPoint = vi.fn(() => null);
});

afterEach(() => {
    resetDropImportForTests();
});

describe('installDropImport', () => {
    it('does nothing at all in a browser tab', () => {
        expect(installDropImport(null)).toBe(false);
        expect(installDropImport(undefined)).toBe(false);
        expect(installDropImport({})).toBe(false);
        expect(installDropImport({event: {}})).toBe(false);
    });

    it('listens for the four events the shell sends, by their exact names', () => {
        const shell = fakeShell();

        expect(installDropImport(shell)).toBe(true);
        expect([...shell.listeners.keys()].sort()).toEqual([
            'shell://drag-drop',
            'shell://drag-enter',
            'shell://drag-leave',
            'shell://drag-over',
        ]);
    });

    /**
     * AND EVERY ONE OF THEM IS ADDRESSED TO THIS WINDOW. A listener that declares no
     * target is `EventTarget::Any`, which receives every window's events no matter how
     * carefully the Rust side used `emit_to`. So dragging between two Tabularr windows
     * raised the Move/Copy question in BOTH, and answering one left the other's dialog
     * standing over a drop already dealt with. Invisible with one window open, which is every
     * session until somebody presses Ctrl+N.
     */
    it('addresses all four to the window it is running in', () => {
        const shell = fakeShell('win-2');

        installDropImport(shell);

        expect([...shell.targets.values()]).toEqual(['win-2', 'win-2', 'win-2', 'win-2']);
    });

    /** A window that cannot name itself still gets its events. See desktop-events.js. */
    it('still listens when the webview cannot name its window', () => {
        const shell = fakeShell();

        installDropImport(shell);

        expect([...shell.targets.values()]).toEqual([undefined, undefined, undefined, undefined]);
    });
});

describe('toCssPixels', () => {
    /**
     * THE BUG THIS EXISTS TO PREVENT IS SILENT ON THE DEVELOPER'S MACHINE. At 100% scaling
     * the ratio is 1 and skipping the division changes nothing; at 150% every hit test lands
     * a third of the way down the page from the cursor, and the only symptom is that drops go
     * into the wrong folder.
     */
    it('turns the shell physical pixels into the CSS pixels a hit test wants', () => {
        expect(toCssPixels(300, {devicePixelRatio: 1.5})).toBe(200);
        expect(toCssPixels(300, {devicePixelRatio: 1})).toBe(300);
    });

    it('treats an absent or nonsense ratio as 1 rather than dividing by zero', () => {
        expect(toCssPixels(300, {devicePixelRatio: 0})).toBe(300);
        expect(toCssPixels(300, {})).toBe(300);
        expect(toCssPixels(300, {devicePixelRatio: NaN})).toBe(300);
    });

    it('reports a coordinate that is not a number as one, rather than as zero', () => {
        // Zero is a real point at the top-left of the window; NaN is not, and the hit test
        // has to be able to tell "no coordinate" from "the corner".
        expect(toCssPixels(undefined, {devicePixelRatio: 1})).toBeNaN();
        expect(toCssPixels('nope', {devicePixelRatio: 1})).toBeNaN();
    });
});

describe('resolveDropTarget', () => {
    it('targets the folder row under the cursor', () => {
        mediaTable('<tr class="folder-row" data-path="F:/Media/Movies/Sci-Fi"><td>x</td></tr>');
        const row = document.querySelector('tr.folder-row');
        cursorOver(row.querySelector('td'));

        const target = resolveDropTarget(10, 20, document, {devicePixelRatio: 1});

        expect(target).toEqual({kind: 'folder', path: 'F:/Media/Movies/Sci-Fi'});
    });

    /**
     * Anything that is not a folder row means the folder already open, which is what makes
     * dropping into the current view work without hunting for a row to aim at.
     */
    it('falls back to the folder in view over a file row or the background', () => {
        mediaTable('<tr class="media-row" data-file-path="F:/Media/Movies/a.mkv"><td>x</td></tr>');
        cursorOver(document.querySelector('tr.media-row td'));

        expect(resolveDropTarget(10, 20, document, {devicePixelRatio: 1})).toEqual({
            kind: 'current',
            path: 'F:/Media/Movies',
        });
    });

    /**
     * A folder row whose path is blank must NOT resolve to an empty destination. It would
     * reach the endpoint as "import into nowhere", and a refusal there reads to the user as
     * the drop having failed rather than as having been aimed at nothing.
     */
    it('ignores a folder row with no path and uses the folder in view', () => {
        mediaTable('<tr class="folder-row" data-path="  "><td>x</td></tr>');
        cursorOver(document.querySelector('tr.folder-row td'));

        expect(resolveDropTarget(10, 20, document, {devicePixelRatio: 1})?.path).toBe('F:/Media/Movies');
    });

    it('resolves nothing on a page that has no folder at all', () => {
        document.body.innerHTML = '<div>settings</div>';

        expect(resolveDropTarget(10, 20, document, {devicePixelRatio: 1})).toBeNull();
    });

    /**
     * The path bar holds the SERVER path. Reading the rendered crumbs instead would hand the
     * endpoint the client spelling on any install with mounts configured.
     */
    it('reads the current folder from the hidden path input, not from the crumbs', () => {
        mediaTable('', '/mnt/media/Movies');
        document.body.insertAdjacentHTML(
            'beforeend',
            '<div class="path-crumbs">Z:\\Movies</div>',
        );

        expect(resolveDropTarget(10, 20, document, {devicePixelRatio: 1})?.path).toBe('/mnt/media/Movies');
    });
});

describe('the highlight', () => {
    it('moves from one folder row to the next and leaves only one behind', () => {
        mediaTable();

        applyDropHighlight({kind: 'folder', path: 'F:/a'});
        expect(grid.store.get('F:/a').dropTarget).toBe(true);

        applyDropHighlight({kind: 'folder', path: 'F:/b'});
        expect(grid.store.get('F:/a').dropTarget).toBeUndefined();
        expect(grid.store.get('F:/b').dropTarget).toBe(true);
    });

    it('marks the path bar when the destination is the folder in view', () => {
        mediaTable();

        applyDropHighlight({kind: 'current', path: 'F:/Media/Movies'});

        expect(document.getElementById('path-nav-input-wrap').classList.contains('is-drop-target')).toBe(true);
    });

    /**
     * A clear that only dropped the element it remembered would leave the class on a copy an
     * HTMX swap drew, and a page claiming a drop target while nothing is being dragged is a
     * lie about where files would go.
     */
    it('sweeps a highlight it never applied itself', () => {
        mediaTable();
        document.getElementById('path-nav-input-wrap').classList.add('is-drop-target');

        clearDropHighlight();

        expect(document.querySelectorAll('.is-drop-target')).toHaveLength(0);
    });
});

describe('autoScrollStep', () => {
    const box = {top: 100, bottom: 500};

    it('does not scroll for a cursor in the middle', () => {
        expect(autoScrollStep(300, box)).toBe(0);
    });

    it('scrolls up near the top edge and down near the bottom', () => {
        expect(autoScrollStep(110, box)).toBeLessThan(0);
        expect(autoScrollStep(495, box)).toBeGreaterThan(0);
    });

    /**
     * A drag passing over the sidebar or the topbar must leave the table alone. Otherwise the
     * list scrolls away under a user who is on their way somewhere else.
     */
    it('does not scroll for a cursor outside the box', () => {
        expect(autoScrollStep(20, box)).toBe(0);
        expect(autoScrollStep(900, box)).toBe(0);
    });

    /**
     * A box shorter than two edge bands has both bands overlapping. The nearer edge has to
     * win; without that the whole of a short table scrolls one way whatever the cursor does.
     */
    it('picks the nearer edge when the bands overlap', () => {
        const short = {top: 0, bottom: 60};

        expect(autoScrollStep(10, short)).toBeLessThan(0);
        expect(autoScrollStep(50, short)).toBeGreaterThan(0);
    });

    it('does not scroll for a coordinate that is not a number', () => {
        expect(autoScrollStep(NaN, box)).toBe(0);
    });
});

describe('a drop', () => {
    /** Drive the module the way the shell does: install, then fire the listener. */
    async function drop(paths, {x = 10, y = 20} = {}) {
        const shell = fakeShell();
        installDropImport(shell);
        await shell.listeners.get('shell://drag-drop')({payload: {x, y, paths}});
        // The handler is deliberately not awaited by the listener (the shell is not waiting on
        // it), so let the promise chain settle.
        await new Promise((resolve) => setTimeout(resolve, 0));
    }

    beforeEach(() => {
        mediaTable('<tr class="folder-row" data-path="F:/Media/Movies/Sci-Fi"><td>x</td></tr>');
        cursorOver(document.querySelector('tr.folder-row td'));
        postJson.mockImplementation((url) => jsonResponse(
            url.endsWith('/preview')
                ? {ok: true, data: {files: 3, bytes: 900, mode: 'copy', destination: 'F:\\Media\\Movies\\Sci-Fi'}}
                // The real shape: ImportController answers with the WHOLE launch result under
                // `job`, so the id is `data.job.job_id` and not `data.job`. This fixture used to
                // say `job: 12`, which no server ever sends, and the table refresh reads that
                // id, so a fixture that disagrees with the endpoint would have gated nothing.
                : {ok: true, data: {files: 3, job: {job_id: 4212, status: 'starting'}}},
        ));
        confirmAsk.mockResolvedValue({confirmed: true, choice: 'ok', checkboxChecked: false, inputValue: ''});
    });

    it('previews first, then imports what the user approved', async () => {
        await drop(['C:\\Downloads\\Show']);

        expect(postJson).toHaveBeenNthCalledWith(1, '/ui/import/preview', {
            sources: ['C:\\Downloads\\Show'],
            destination_dir: 'F:/Media/Movies/Sci-Fi',
            mode: 'copy',
        }, expect.any(Function));
        expect(confirmAsk).toHaveBeenCalledTimes(1);
        expect(postJson).toHaveBeenNthCalledWith(2, '/ui/import', {
            sources: ['C:\\Downloads\\Show'],
            destination_dir: 'F:/Media/Movies/Sci-Fi',
            mode: 'copy',
        }, expect.any(Function));
        expect(toast.success).toHaveBeenCalled();
    });

    it('names what was dropped whole, a backslash in a name of Linux or a Mac included', async () => {
        await drop(['/home/ana/AC\\DC.mkv', 'C:\\Downloads\\Show']);

        expect(JSON.stringify(confirmAsk.mock.calls[0]).replaceAll('\\\\', '\\')).toContain('From: \u2068AC\\DC.mkv\u2069, \u2068Show\u2069. 3 files in total.');
    });

    it.each([
        ['copy', 'ok', 'Copying', 1, '1 file'],
        ['copy', 'ok', 'Copying', 2, '2 files'],
        ['copy', 'ok', 'Copying', 1234, '1,234 files'],
        ['move', 'alt', 'Moving', 1, '1 file'],
        ['move', 'alt', 'Moving', 2, '2 files'],
        ['move', 'alt', 'Moving', 1234, '1,234 files'],
    ])('preserves the %s toast with %s choice and %s wording for %i files', async (mode, choice, verb, count, text) => {
        postJson.mockImplementation((url) => jsonResponse(url.endsWith('/preview')
            ? {ok: true, data: {files: count, bytes: 900, mode, destination: 'F:\\Media\\Movies\\Sci-Fi'}}
            : {ok: true, data: {files: count, job: {job_id: 4212, status: 'starting'}}}));
        confirmAsk.mockResolvedValue({confirmed: true, choice, checkboxChecked: false, inputValue: ''});

        await drop(['C:\\Downloads\\Show']);

        expect(toast.success).toHaveBeenCalledWith(`${verb} ${text} into \u2068F:\u2069\\\u2068Media\u2069\\\u2068Movies\u2069\\\u2068Sci-Fi\u2069.`, {placement: 'stack'});
    });

    /**
     * A source still being written holds the job back, so nothing is copying yet. A success
     * toast saying "Copying" would read as an import that then never happened.
     */
    it.each([
        ['copy', 'ok', 1, 1, '1 file is still being written, so copying 1 file into \u2068D:\u2069/\u2068Media\u2069/\u2068Films\u2069 waits until it has finished.'],
        ['move', 'alt', 3, 2, '2 files are still being written, so moving 3 files into \u2068D:\u2069/\u2068Media\u2069/\u2068Films\u2069 waits until they have finished.'],
    ])('says a %s with %s choice waits for files still being written', async (mode, choice, count, waiting, text) => {
        postJson.mockImplementation((url) => jsonResponse(url.endsWith('/preview')
            ? {ok: true, data: {files: count, bytes: 900, mode, destination: 'D:/Media/Films'}}
            : {ok: true, data: {files: count, waiting, starts_after: '2026-11-09 12:02:00', job: {job_id: 4212, status: 'queued', task_key: '70f261a3'}}}));
        confirmAsk.mockResolvedValue({confirmed: true, choice, checkboxChecked: false, inputValue: ''});

        await drop(['C:/Downloads/Show']);

        expect(toast.success).not.toHaveBeenCalled();
        expect(toast.info).toHaveBeenCalledWith(text, {placement: 'stack'});
    });

    /**
     * THE PATHS GO OVER AS THEY CAME IN. They are the CLIENT's spelling. Backslashes, the
     * user's drive letters, and the endpoint is the single place that maps them to server
     * form (ImportController::asServerPath). A well-meant `replace(/\\/g, '/')` here, or a
     * `toClientPath()` on something already in client form, would corrupt exactly the
     * deployments the translation exists for.
     */
    it('sends the shell paths verbatim, separators and all', async () => {
        await drop(['\\\\nas\\share\\Show\\a.mkv', 'Z:\\Downloads\\b.mkv']);

        expect(postJson.mock.calls[0][1].sources).toEqual([
            '\\\\nas\\share\\Show\\a.mkv',
            'Z:\\Downloads\\b.mkv',
        ]);
    });

    /** One solid button: Copy here commits, and Move here is the alternative commit. */
    it('asks with Copy Here as the one solid button', async () => {
        await drop(['C:\Downloads\a.mkv']);

        expect(await confirmFooter(confirmAsk.mock.calls[0][0])).toEqual([
            ['Cancel', 'btn--ghost'],
            ['Move Here', 'btn--secondary'],
            ['Copy Here', 'btn--primary'],
        ]);
    });

    it('imports as a move when the user picks the second button', async () => {
        confirmAsk.mockResolvedValue({confirmed: true, choice: 'alt', checkboxChecked: false, inputValue: ''});

        await drop(['C:\\Downloads\\a.mkv']);

        expect(postJson.mock.calls[1]).toEqual(['/ui/import', expect.objectContaining({mode: 'move'}), expect.any(Function)]);
    });

    /**
     * THE WIRE THE WHOLE REFRESH HANGS OFF, asserted end to end because it crosses PHP,
     * HTTP and JS. `data.job` is the entire launch result, so the id is one level deeper than
     * it looks; reading `data.job` instead of `data.job.job_id` would yield an object, stringify
     * to "[object Object]", match no task event, and leave the table quietly stale forever.
     */
    it('waits on the job id the endpoint actually returned', async () => {
        await drop(['C:\\Downloads\\a.mkv']);

        expect(refreshMediaTable).not.toHaveBeenCalled();

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 4212, status: 'completed'}),
        }));

        expect(refreshMediaTable).toHaveBeenCalledWith('import-finished');
    });

    /** A refused launch has no job, so nothing may be left waiting on one. */
    it('waits on nothing when the import was never queued', async () => {
        postJson.mockImplementation((url) => jsonResponse(
            url.endsWith('/preview')
                ? {ok: true, data: {files: 1, destination: 'F:\\Media'}}
                : {ok: false, error: 'Nope.'},
            url.endsWith('/preview') ? 200 : 400,
        ));

        await drop(['C:\\Downloads\\a.mkv']);

        window.dispatchEvent(new CustomEvent('task-progress-event', {
            detail: JSON.stringify({task_job_id: 4212, status: 'completed'}),
        }));

        expect(refreshMediaTable).not.toHaveBeenCalled();
    });

    /**
     * Cancel must reach the endpoint not at all. The preview has already run, so a flow that
     * treated "no answer" as the default would import on a dismissed dialog.
     */
    it('imports nothing when the question is canceled', async () => {
        confirmAsk.mockResolvedValue({confirmed: false, choice: 'cancel', checkboxChecked: false, inputValue: ''});

        await drop(['C:\\Downloads\\a.mkv']);

        expect(postJson).toHaveBeenCalledTimes(1);
        expect(postJson.mock.calls[0][0]).toBe('/ui/import/preview');
    });

    /**
     * A refusal is the user's to act on. A folder already in the library, a name that exists,
     * a batch over the cap. So it arrives BEFORE the question rather than after it.
     */
    it('reports a refused preview and never asks the question', async () => {
        postJson.mockImplementation(() => jsonResponse({ok: false, error: 'F:\Media\Movies\Sci-Fi is already inside your library folder F:\Media.'}, 400));

        await drop(['F:\\Media\\Movies\\Sci-Fi']);

        expect(toast.error).toHaveBeenCalledWith('F:\Media\Movies\Sci-Fi is already inside your library folder F:\Media.', {placement: 'stack'});
        expect(confirmAsk).not.toHaveBeenCalled();
    });

    /**
     * A DROP THAT DOES NOTHING AND SAYS NOTHING IS INDISTINGUISHABLE FROM A BROKEN BRIDGE.
     * That is how a missing channel hid as "drag-out doesn't work" for a day; the inbound half
     * gets the sentence the outbound half had to learn.
     */
    it('says so when the drop carried nothing readable', async () => {
        await drop([]);

        expect(toast.error).toHaveBeenCalled();
        expect(postJson).not.toHaveBeenCalled();
    });

    it('says so when there is nowhere on the page to import into', async () => {
        document.body.innerHTML = '<div>settings</div>';
        cursorOver(null);

        await drop(['C:\\Downloads\\a.mkv']);

        expect(toast.error).toHaveBeenCalled();
        expect(postJson).not.toHaveBeenCalled();
    });

    it('clears the highlight before it asks anything', async () => {
        const row = document.querySelector('tr.folder-row');
        row.classList.add('is-drop-target');

        await drop(['C:\\Downloads\\a.mkv']);

        expect(row.classList.contains('is-drop-target')).toBe(false);
    });

    /** A network failure must arrive as a sentence, not as an unhandled rejection. */
    it('reports a request that could not be made at all', async () => {
        postJson.mockImplementation(() => Promise.reject(new Error('offline')));

        await drop(['C:\\Downloads\\a.mkv']);

        expect(toast.error).toHaveBeenCalledWith('Tabularr’s server could not be reached. Check that Tabularr is still running and that this computer can reach it, then try again.', {placement: 'stack'});
    });
});

describe('the over-stream', () => {
    it('highlights the row the cursor is over as the drag moves', async () => {
        mediaTable(
            '<tr class="folder-row" id="a" data-path="F:/a"><td>a</td></tr>'
            + '<tr class="folder-row" id="b" data-path="F:/b"><td>b</td></tr>',
        );
        const shell = fakeShell();
        installDropImport(shell);

        cursorOver(document.querySelector('#a td'));
        await shell.listeners.get('shell://drag-enter')({payload: {x: 0, y: 0, paths: ['C:\\a.mkv']}});
        expect(grid.store.get('F:/a').dropTarget).toBe(true);

        cursorOver(document.querySelector('#b td'));
        await shell.listeners.get('shell://drag-over')({payload: {x: 0, y: 40, paths: []}});
        expect(grid.store.get('F:/a').dropTarget).toBeUndefined();
        expect(grid.store.get('F:/b').dropTarget).toBe(true);

        await shell.listeners.get('shell://drag-leave')({payload: null});
        expect(grid.store.get('F:/b').dropTarget).toBeUndefined();
        expect(document.querySelectorAll('.is-drop-target')).toHaveLength(0);
    });

    it('scrolls the table when the cursor sits on its bottom edge', async () => {
        mediaTable('<tr class="folder-row" data-path="F:/a"><td>a</td></tr>');
        const scroller = document.querySelector('.virtual-table-shell');
        scroller.getBoundingClientRect = () => ({top: 100, bottom: 500, height: 400});
        scroller.scrollTop = 0;
        cursorOver(document.querySelector('tr.folder-row td'));

        const shell = fakeShell();
        installDropImport(shell);
        await shell.listeners.get('shell://drag-over')({payload: {x: 10, y: 495, paths: []}});

        expect(scroller.scrollTop).toBeGreaterThan(0);
    });
});

/**
 * AN IMPORT IS A BACKGROUND TASK, WHICH IS THE WHOLE REASON THIS EXISTS.
 *
 * `POST /ui/import` only queues the work. The files reach the destination, and the rows reach
 * the database. Seconds later, in the task worker. Refreshing when the request returns asks
 * the same query the user is already looking at, gets the same answer, and reads as "the import
 * did nothing"; production reported exactly that, having to re-navigate the folder by hand.
 */
describe('showing imported files once they have actually arrived', () => {
    /** A Mercure task message, which arrives as a raw JSON string, not an object. */
    function taskEvent(detail) {
        window.dispatchEvent(new CustomEvent('task-progress-event', {detail}));
    }

    beforeEach(() => {
        resetDropImportForTests();
        vi.clearAllMocks();
    });

    it('refreshes the table when the job it started reports finished', () => {
        expect(watchImportJob(4212)).toBe(true);

        taskEvent(JSON.stringify({task_job_id: 4212, status: 'completed'}));

        expect(refreshMediaTable).toHaveBeenCalledWith('import-finished');
    });

    /** The event carries a raw string, but an already-parsed object must not break it either. */
    it('reads the payload whether it arrives parsed or as a string', () => {
        watchImportJob(7);

        taskEvent({task_job_id: '7', status: 'completed'});

        expect(refreshMediaTable).toHaveBeenCalledTimes(1);
    });

    /**
     * AND NOT FOR SOMEBODY ELSE'S TASK. A scan, a conversion, a subtitle run. The stream
     * carries every one of them. Refreshing on any terminal event would yank the table out from
     * under someone who is reading it, at a moment they have no way to connect to anything they
     * did.
     */
    it('ignores tasks this page did not start', () => {
        watchImportJob(4212);

        taskEvent(JSON.stringify({task_job_id: 9999, status: 'completed'}));

        expect(refreshMediaTable).not.toHaveBeenCalled();
    });

    /** Progress is not arrival: refreshing mid-import shows a folder that is still filling. */
    it('waits for a terminal status rather than any progress at all', () => {
        watchImportJob(4212);

        taskEvent(JSON.stringify({task_job_id: 4212, status: 'running'}));
        taskEvent(JSON.stringify({task_job_id: 4212, status: 'starting'}));

        expect(refreshMediaTable).not.toHaveBeenCalled();
    });

    /**
     * A canceled import has usually already written some of its files, so the table is stale
     * in exactly the same way. Leaving cancel out would make it the one path that silently lies
     * about what is on disk.
     */
    it('refreshes for every way a job can end, cancel included', () => {
        for (const status of ['completed', 'completed_with_errors', 'failed', 'canceled']) {
            vi.clearAllMocks();
            resetDropImportForTests();
            watchImportJob(1);

            taskEvent(JSON.stringify({task_job_id: 1, status}));

            expect(refreshMediaTable, `${status} leaves the table stale`).toHaveBeenCalledTimes(1);
        }
    });

    /**
     * A re-delivered terminal event is normal. A reconnecting Mercure subscriber replays the
     * topic's last message, and a second refresh would re-fetch the table under the user for
     * no reason.
     */
    it('refreshes once per job, however many times the event arrives', () => {
        watchImportJob(4212);

        taskEvent(JSON.stringify({task_job_id: 4212, status: 'completed'}));
        taskEvent(JSON.stringify({task_job_id: 4212, status: 'completed'}));

        expect(refreshMediaTable).toHaveBeenCalledTimes(1);
    });

    /**
     * A run that finds a file still being written queues it again as a new job, whose id the
     * page never saw. That job is an import too, so it refreshes the table, once.
     */
    it('refreshes for an import queued again under a new id, once', () => {
        watchImportJob(4212, document, '70f261a3');

        taskEvent(JSON.stringify({task_job_id: 4213, task_key: '70f261a3', status: 'completed'}));
        taskEvent(JSON.stringify({task_job_id: 4213, task_key: '70f261a3', status: 'completed'}));
        taskEvent(JSON.stringify({task_job_id: 5000, task_key: 'deadbeef', status: 'completed'}));

        expect(refreshMediaTable).toHaveBeenCalledTimes(1);
    });

    /** Two imports queued back to back both get their row. */
    it('waits on every job it was given', () => {
        watchImportJob(1);
        watchImportJob(2);

        taskEvent(JSON.stringify({task_job_id: 2, status: 'completed'}));
        taskEvent(JSON.stringify({task_job_id: 1, status: 'completed'}));

        expect(refreshMediaTable).toHaveBeenCalledTimes(2);
    });

    /**
     * A launch whose shape this code does not understand must not leave an entry waiting
     * forever, and must not be treated as a job either, or the next event with no id at all
     * would match it.
     */
    it('refuses a job id that is not one', () => {
        expect(watchImportJob(undefined)).toBe(false);
        expect(watchImportJob(null)).toBe(false);
        expect(watchImportJob('')).toBe(false);
        expect(watchImportJob(0)).toBe(false);

        taskEvent(JSON.stringify({task_job_id: 0, status: 'completed'}));
        taskEvent(JSON.stringify({status: 'completed'}));

        expect(refreshMediaTable).not.toHaveBeenCalled();
    });

    it('survives a payload that is not JSON at all', () => {
        watchImportJob(4212);

        expect(() => taskEvent('<html>gateway timeout</html>')).not.toThrow();
        expect(refreshMediaTable).not.toHaveBeenCalled();
    });
});

describe('importing into the folder on screen', () => {
    beforeEach(() => {
        postJson.mockImplementation((url) => jsonResponse(
            url.endsWith('/preview')
                ? {ok: true, data: {files: 2, bytes: 900, mode: 'copy', destination: 'F:\Media\Movies'}}
                : {ok: true, data: {files: 2, job: {job_id: 77, status: 'starting'}}},
        ));
        confirmAsk.mockResolvedValue({confirmed: true, choice: 'ok', checkboxChecked: false, inputValue: ''});
    });

    /**
     * FILES BUT NOWHERE TO PUT THEM MUST SAY SO. There is no folder on screen in a search or
     * filter view, so this used to resolve to "" and return in silence, which is exactly what a
     * keyboard shortcut that was never wired up looks like, and it is the failure mode this
     * module's own header refuses to allow. The DROP door already reports the same state out
     * loud; the paste door was the one left quiet.
     */
    it('says so when there is no folder on screen to import into', async () => {
        document.body.innerHTML = '<section id="media-table-wrapper"></section>';

        await importPathsInto(['D:\Downloads\a.mkv'], '');

        expect(toast.error, 'silence here is indistinguishable from a broken shortcut')
            .toHaveBeenCalledWith(expect.stringContaining('Open the folder'));
        expect(postJson, 'nothing may be sent without a destination').not.toHaveBeenCalled();
    });

    /**
     * AN IMPORT CREATES FILES IN THE DESTINATION, so the destination's library is what
     * decides. It is refused before the preview is even asked for, because a preview
     * builds a plan for an import that cannot land.
     */
    it('refuses an import into a read-only library and asks the server nothing', async () => {
        mediaTable('<tr class="folder-row" data-path="F:/Media/Movies" data-read-only="1"></tr>');

        await importPathsInto(['D:\\Downloads\\a.mkv'], 'F:/Media/Movies');

        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('This library is read only'));
        expect(postJson, 'nothing may be previewed for an import that cannot land').not.toHaveBeenCalled();
    });

    /** The general setting refuses every destination, with its own sentence. */
    it('refuses an import while the whole install is read only', async () => {
        mediaTable('<tr class="folder-row" data-path="F:/Media/Movies"></tr>');
        document.body.dataset.libraryReadOnly = '1';

        await importPathsInto(['D:\\Downloads\\a.mkv'], 'F:/Media/Movies');

        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('Library Access is read only'));
        expect(postJson).not.toHaveBeenCalled();

        delete document.body.dataset.libraryReadOnly;
    });

    /**
     * AND THE EMPTY CASE STAYS SILENT. Ctrl+V on a clipboard full of text reaches here with no
     * paths, constantly; a toast for it would fire all day and tell nobody anything.
     */
    it('stays silent when there is nothing to import', async () => {
        document.body.innerHTML = '<section id="media-table-wrapper"></section>';

        await importPathsInto([], '');

        expect(toast.error).not.toHaveBeenCalled();
        expect(postJson).not.toHaveBeenCalled();
    });

    /** A cut says so in the question, which still asks before anything moves. */
    it('warns that these files were cut when the clipboard said so', async () => {
        mediaTable();

        await importPathsInto(['D:\Downloads\a.mkv'], '', document, {cut: true});

        const asked = confirmAsk.mock.calls[0][0];
        expect(asked.detail).toContain('cut');
        expect(asked.detail).toContain('Move Here');
    });

    /**
     * A cut asked for a move, so Move Here is the primary button, as it is for a paste of the
     * app's own cut rows, and Copy Here the alternative.
     */
    it('makes move the primary button for a cut', async () => {
        mediaTable();

        await importPathsInto(['D:\Downloads\a.mkv'], '', document, {cut: true});

        const asked = confirmAsk.mock.calls[0][0];
        expect(asked.okLabel).toBe('Move Here');
        expect(asked.altOk.label).toBe('Copy Here');
    });

    /** Each button launches what it says, whichever one is primary. */
    it.each([
        [true, 'ok', 'move'],
        [true, 'alt', 'copy'],
        [false, 'ok', 'copy'],
        [false, 'alt', 'move'],
    ])('a paste with cut %s and the %s button launches a %s', async (cut, choice, mode) => {
        mediaTable();
        confirmAsk.mockResolvedValue({confirmed: true, choice, checkboxChecked: false, inputValue: ''});

        await importPathsInto(['D:\Downloads\a.mkv'], '', document, {cut});

        expect(postJson.mock.calls[1]).toEqual(['/ui/import', expect.objectContaining({mode}), expect.any(Function)]);
    });

    /** An ordinary copy-paste says nothing extra. */
    it('adds no warning when the files were only copied', async () => {
        mediaTable();

        await importPathsInto(['D:\Downloads\a.mkv'], '', document, {cut: false});

        expect(confirmAsk.mock.calls[0][0].detail).not.toContain('cut');
    });
});

describe('internalMark — is this drag OUR OWN rows?', () => {
    /** @param {object} payload */
    function mark(payload) {
        return internalMark(JSON.stringify(payload));
    }

    it('recognizes a drag from another window of this same server', () => {
        expect(mark({origin: window.location.origin, fileIds: [7, 9], folderPaths: []}))
            .toEqual({fileIds: [7, 9], folderPaths: []});
    });

    /**
     * THE ORIGIN CHECK, and it is the assertion that matters most in this file.
     *
     * Two installations on one machine answer on different ports. A drop from one into the
     * other is genuinely an IMPORT. The receiving library has never seen those files and has
     * no row to move. So acting on the sender's row ids would move files by id numbers that
     * mean something entirely different in the receiving database.
     */
    it('treats another installation as foreign, however well-formed its mark', () => {
        expect(mark({origin: 'http://localhost:9999', fileIds: [7], folderPaths: []})).toBeNull();
    });

    it('ignores a drag that carries no mark at all — every drag from Explorer', () => {
        expect(internalMark(undefined)).toBeNull();
        expect(internalMark(null)).toBeNull();
        expect(internalMark('')).toBeNull();
    });

    /**
     * The payload crossed the OS clipboard, where any process could publish the same format.
     * Nothing in it is trusted to be present, to be the right type, or to be JSON.
     */
    it('refuses anything malformed rather than half-reading it', () => {
        expect(internalMark('{not json')).toBeNull();
        expect(mark({origin: window.location.origin})).toBeNull();
        expect(mark({origin: window.location.origin, fileIds: [], folderPaths: []})).toBeNull();
        expect(mark({origin: window.location.origin, fileIds: 'seven', folderPaths: 'here'})).toBeNull();
    });

    it('drops ids that are not real row ids and keeps the rest', () => {
        expect(mark({
            origin: window.location.origin,
            fileIds: [3, 0, -1, 'x', 4.5, 8],
            folderPaths: ['F:/Media/Show', '', 12],
        })).toEqual({fileIds: [3, 8], folderPaths: ['F:/Media/Show']});
    });
});

describe('our own rows dropped back into our own window', () => {
    /** The move/copy endpoints answer HTMX-style: 200 + a header on success. */
    function triggerResponse(event, payload = {succeeded: 2}) {
        return Promise.resolve({
            ok: true,
            status: 200,
            headers: {get: (name) => (name === 'HX-Trigger-After-Swap'
                ? JSON.stringify({[event]: payload})
                : null)},
            text: () => Promise.resolve(''),
        });
    }

    /** A refusal: also 200, but the dialog's markup with the reason inside it. */
    function refusalResponse(reason) {
        return Promise.resolve({
            ok: true,
            status: 200,
            headers: {get: () => null},
            text: () => Promise.resolve(
                '<div class="inline-status inline-status--error" role="alert"><span class="inline-status__text">' + reason + '</span></div>',
            ),
        });
    }

    /** Drive a marked drop the way the shell does. */
    async function dropOurOwn(markPayload) {
        const shell = fakeShell();
        installDropImport(shell);
        await shell.listeners.get('shell://drag-drop')({payload: {
            x: 10,
            y: 20,
            paths: ['F:\\Media\\Shows\\Season 01'],
            internal: JSON.stringify({origin: window.location.origin, ...markPayload}),
        }});
        await new Promise((resolve) => setTimeout(resolve, 0));
    }

    beforeEach(() => {
        mediaTable('<tr class="folder-row" data-path="F:/Media/Movies/Sci-Fi"><td>x</td></tr>');
        cursorOver(document.querySelector('tr.folder-row td'));
        postJson.mockImplementation(() => triggerResponse('ctx:pathMoved'));
        confirmAsk.mockResolvedValue({confirmed: true, choice: 'ok', checkboxChecked: false, inputValue: ''});
    });

    /**
     * THE FLATTENING BUG THIS SPLIT EXISTS TO PREVENT.
     *
     * The endpoint picks between "move these folders, keeping their subtrees" and "move these
     * files into the destination" from ONE `operation_mode`, and it refuses folders mode
     * outright when any file id is also posted. So a folder and a loose file sent as one
     * request land in files mode, where every file the folder contains is expanded and placed
     * directly in the destination. The subtree silently flattened and the emptied tree pruned
     * behind it. Two launches is what keeps each half doing what the user watched it do.
     */
    it('splits a folder and a loose file into two launches, each naming its own mode', async () => {
        await dropOurOwn({fileIds: [7], folderPaths: ['F:/Media/Shows/Season 01']});

        expect(postJson).toHaveBeenCalledTimes(2);
        expect(postJson).toHaveBeenNthCalledWith(1, '/partials/ctx-dialog/move', {
            file_ids: [],
            folder_paths: ['F:/Media/Shows/Season 01'],
            operation_mode: 'folders',
            destination_path: 'F:/Media/Movies/Sci-Fi',
        });
        expect(postJson).toHaveBeenNthCalledWith(2, '/partials/ctx-dialog/move', {
            file_ids: [7],
            folder_paths: [],
            operation_mode: 'files',
            destination_path: 'F:/Media/Movies/Sci-Fi',
        });
    });

    /**
     * `operation_mode` IS always SENT, never left to the endpoint's fallback, which reads
     * "no files and at least one folder" as folders mode. That happens to be right here, and a
     * single stray id would flip the whole request into the flattening above.
     */
    it('names the mode even when only folders are dragged', async () => {
        await dropOurOwn({fileIds: [], folderPaths: ['F:/Media/Shows/Season 01']});

        expect(postJson).toHaveBeenCalledTimes(1);
        expect(postJson.mock.calls[0][1]).toMatchObject({operation_mode: 'folders', file_ids: []});
    });

    it('names it for a file-only drag too', async () => {
        await dropOurOwn({fileIds: [7, 9], folderPaths: []});

        expect(postJson).toHaveBeenCalledTimes(1);
        expect(postJson.mock.calls[0][1]).toMatchObject({
            operation_mode: 'files',
            file_ids: [7, 9],
            folder_paths: [],
        });
    });

    /** One solid button: Move here commits, and Copy here is the alternative commit. */
    it('asks with Move Here as the one solid button', async () => {
        await dropOurOwn({fileIds: [7], folderPaths: []});

        expect(await confirmFooter(confirmAsk.mock.calls[0][0])).toEqual([
            ['Cancel', 'btn--ghost'],
            ['Copy Here', 'btn--secondary'],
            ['Move Here', 'btn--primary'],
        ]);
    });

    /** The alternative button is the COPY here. Move is primary inside your own library. */
    it('copies through the copy endpoint when the second button is picked', async () => {
        confirmAsk.mockResolvedValue({confirmed: true, choice: 'alt', checkboxChecked: false, inputValue: ''});
        postJson.mockImplementation(() => triggerResponse('ctx:pathCopied'));

        await dropOurOwn({fileIds: [7], folderPaths: []});

        expect(postJson.mock.calls[0][0]).toBe('/partials/ctx-dialog/copy');
    });

    /**
     * A folder dropped onto ITSELF drops out of the gesture rather than failing it. A drag
     * of two folders onto one of them still moves the other, which is what Explorer does.
     */
    it('drops a folder dropped onto itself but still moves the rest', async () => {
        await dropOurOwn({
            fileIds: [],
            folderPaths: ['F:/Media/Movies/Sci-Fi', 'F:/Media/Shows/Season 01'],
        });

        expect(postJson).toHaveBeenCalledTimes(1);
        expect(postJson.mock.calls[0][1].folder_paths).toEqual(['F:/Media/Shows/Season 01']);
    });

    it('does nothing at all when the only thing dragged was the target itself', async () => {
        await dropOurOwn({fileIds: [], folderPaths: ['F:/Media/Movies/Sci-Fi']});

        expect(postJson).not.toHaveBeenCalled();
        expect(confirmAsk).not.toHaveBeenCalled();
    });

    /**
     * A HALF THAT WAS REFUSED MUST SAY SO EVEN WHEN THE OTHER HALF WENT. Reporting only the
     * success would leave the user watching for folders that were never going to move.
     */
    it('reports a refused half alongside the one that launched', async () => {
        postJson.mockImplementation((url, body) => (body.operation_mode === 'folders'
            ? refusalResponse('Cannot continue: destination files already exist: a.mkv.')
            : triggerResponse('ctx:pathMoved')));

        await dropOurOwn({fileIds: [7], folderPaths: ['F:/Media/Shows/Season 01']});

        expect(toast.success).toHaveBeenCalledWith(expect.stringContaining('1 file'));
        expect(toast.error).toHaveBeenCalledWith(
            expect.stringContaining('Cannot continue: destination files already exist'),
        );
        expect(toast.error.mock.calls[0][0]).toContain('Part of that could not be done');
    });

    /** Both halves refused: no success claimed, and the reasons carried through. */
    it('claims nothing when every launch was refused', async () => {
        postJson.mockImplementation(() => refusalResponse('Cannot continue: nope.'));

        await dropOurOwn({fileIds: [7], folderPaths: ['F:/Media/Shows/Season 01']});

        expect(toast.success).not.toHaveBeenCalled();
        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('Cannot continue: nope.'));
        expect(toast.error.mock.calls[0][0]).not.toContain('Part of that');
    });

    /**
     * One event per launch, carrying that launch's own rows. Context-menus.js removes exactly
     * what each one started.
     */
    it('raises the dialog event once per launch', async () => {
        const seen = [];
        document.body.addEventListener('ctx:pathMoved', (event) => seen.push(event.detail));

        await dropOurOwn({fileIds: [7], folderPaths: ['F:/Media/Shows/Season 01']});

        expect(seen).toHaveLength(2);
    });

    /**
     * The server sends the moved files in the body and the run in the header, so the event a
     * launch raises carries both, as the dialog's own event does.
     */
    it('gives the event the files the answer carries in its body', async () => {
        postJson.mockImplementation(() => Promise.resolve({
            ok: true,
            status: 200,
            headers: {get: (name) => ({
                'HX-Trigger-After-Swap': JSON.stringify({'ctx:pathMoved': {succeeded: 1, jobId: 31}}),
                'X-Trigger-Body': 'ctx:pathMoved',
            })[name] ?? null},
            text: () => Promise.resolve(JSON.stringify({'ctx:pathMoved': {fileIds: [7], folderPaths: []}})),
        }));
        const seen = [];
        document.body.addEventListener('ctx:pathMoved', (event) => seen.push(event.detail));

        await dropOurOwn({fileIds: [7], folderPaths: []});

        expect(seen).toEqual([{succeeded: 1, jobId: 31, fileIds: [7], folderPaths: []}]);
    });

    /** Folders and files are counted separately, because they are moved differently. */
    it('says how many folders and how many files, not how many items', async () => {
        await dropOurOwn({fileIds: [7, 9], folderPaths: ['F:/Media/Shows/Season 01']});

        expect(confirmAsk.mock.calls[0][0].message).toContain('1 folder and 2 files');
    });
});
