/**
 * Tests for folder-task-totals.js. Which runs a page follows, what it asks the server, how
 * often, and the badge a folder row the canvas grid holds draws from the answer.
 * folder-task-totals-grid.test.js covers how a grid binds the totals.
 *
 * Mirrors: web/assets/js/app/folder-task-totals.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

import {GridStore} from '../../web/assets/js/app/grid-store.js';

/** @type {any} */
let grid = null;

vi.mock('app/json-request', () => ({requestJson: vi.fn()}));
vi.mock('app/media-grid', () => ({getMediaGrid: () => grid, onMediaGrid: () => () => {}}));

const {requestJson} = await import('app/json-request');
const {initFolderTaskTotals, noteFolderTaskJobProgress, renderFolderTaskTotals, runShowsFolderTotals, runsWithoutFiles, trackFolderTaskJob, trackedJobs} = await import('app/folder-task-totals');

/** A grid holding two folder rows of the folder view, or tree rows when the view is "tree". */
function table(view = 'folder', paths = ['/media/Show/Season 01', '/media/Show/Season 02']) {
    document.body.innerHTML = `<input id="view-mode" value="${view}">`;
    const held = paths.map((path) => ({id: path, kind: 'folder', attrs: {path}, cells: ['']}));
    grid = {
        store: new GridStore(() => {}),
        *heldRows() {
            yield* held;
        },
    };
}

/** The answer of POST /ui/tasks/{id}/folder-totals. */
function answer(folders, extra = {}) {
    return {ok: true, status: 200, message: '', data: {ok: true, data: {task_label: 'Edit Tracks', active: true, too_large: false, holds_files: true, folders, ...extra}}};
}

/** The badge a folder row draws, read from the grid's row store, or null. */
function badge(path) {
    const html = grid?.store.get(path).badge;
    if (!html) {
        return null;
    }
    const host = document.createElement('div');
    host.innerHTML = html;
    return host.querySelector('[data-folder-task-total]');
}

/** Lets the scheduled request run and its answer arrive. */
async function settle() {
    await vi.advanceTimersByTimeAsync(0);
}

describe('folder task totals', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        requestJson.mockReset();
    });

    afterEach(() => {
        for (const id of [...trackedJobs.keys()]) {
            clearTimeout(trackedJobs.get(id).timer);
            trackedJobs.delete(id);
        }
        runsWithoutFiles.clear();
        vi.useRealTimers();
        document.body.replaceChildren();
        grid = null;
    });

    it("asks for the run's totals in the folders the table draws", async () => {
        table();
        requestJson.mockResolvedValue(answer({}));
        trackFolderTaskJob('7');
        await settle();
        expect(requestJson).toHaveBeenCalledWith('/ui/tasks/7/folder-totals', {
            json: {folders: ['/media/Show/Season 01', '/media/Show/Season 02'], subtree: false},
        });
    });

    it('asks in parts of 2,000 folders, the most the server takes, and draws every part', async () => {
        const paths = Array.from({length: 2001}, (_, index) => `/media/Show ${index}`);
        table('tree', paths);
        requestJson
            .mockResolvedValueOnce(answer({'/media/Show 0': {total: 1, finished: 1, failed: 0}}))
            .mockResolvedValueOnce(answer({'/media/Show 2000': {total: 2, finished: 1, failed: 0}}));
        trackFolderTaskJob('7');
        await settle();
        expect(requestJson).toHaveBeenCalledTimes(2);
        expect(requestJson.mock.calls[0][1].json.folders).toEqual(paths.slice(0, 2000));
        expect(requestJson.mock.calls[1][1].json.folders).toEqual(['/media/Show 2000']);
        expect(badge('/media/Show 0')?.textContent).toContain('1 of 1');
        expect(badge('/media/Show 2000')?.textContent).toContain('1 of 2');
    });

    it('asks a tree for the subtree of each folder', async () => {
        table('tree', ['/media/Show']);
        requestJson.mockResolvedValue(answer({}));
        trackFolderTaskJob('7');
        await settle();
        expect(requestJson.mock.calls[0][1].json.subtree).toBe(true);
    });

    it('asks for everything under a title, and for a folder alone inside one', async () => {
        table('posters', ['/media/Show']);
        requestJson.mockResolvedValue(answer({}));
        document.body.insertAdjacentHTML('beforeend', '<div id="media-table-wrapper"><div class="virtual-table-shell" data-view="posters"></div></div>');
        trackFolderTaskJob('7');
        await settle();
        document.querySelector('.virtual-table-shell').dataset.view = 'folder';
        trackFolderTaskJob('8');
        await settle();
        expect(requestJson.mock.calls.map((call) => call[1].json.subtree)).toEqual([true, false]);
    });

    it('draws a working run as its task and count, spinning', async () => {
        table();
        requestJson.mockResolvedValue(answer({'/media/Show/Season 01': {total: 5, finished: 3, failed: 0}}));
        trackFolderTaskJob('7');
        await settle();
        const drawn = badge('/media/Show/Season 01');
        expect(drawn.textContent.trim()).toBe('Edit Tracks 3 of 5');
        expect(drawn.className).toBe('badge badge--sm badge--info folder-file-count');
        expect(drawn.querySelector('i').className).toContain('fa-spin');
        expect(drawn.getAttribute('data-tooltip')).toBe('Edit Tracks finished 3 of the 5 files it runs on in this folder.');
        expect(badge('/media/Show/Season 02')).toBeNull();
    });

    /** The mockup colors a folder with a failure while the run still works on it. */
    it('draws a working run with a failure in the danger color, spinning', async () => {
        table();
        requestJson.mockResolvedValue(answer({'/media/Show/Season 01': {total: 5, finished: 3, failed: 1}}));
        trackFolderTaskJob('7');
        await settle();
        const drawn = badge('/media/Show/Season 01');
        expect(drawn.textContent.trim()).toBe('Edit Tracks 3 of 5, 1 failed');
        expect(drawn.className).toBe('badge badge--sm badge--danger folder-file-count');
        expect(drawn.querySelector('i').className).toContain('fa-spin');
    });

    it('draws a finished run with its failures', async () => {
        table();
        requestJson.mockResolvedValue(answer({'/media/Show/Season 01': {total: 5, finished: 5, failed: 1}}, {active: false}));
        trackFolderTaskJob('7', {active: false});
        await settle();
        const drawn = badge('/media/Show/Season 01');
        expect(drawn.textContent.trim()).toBe('Edit Tracks 5 of 5, 1 failed');
        expect(drawn.className).toBe('badge badge--sm badge--danger folder-file-count');
        expect(drawn.getAttribute('data-tooltip')).toBe('Edit Tracks finished 5 of the 5 files it runs on in this folder.\n1 of them failed.');
    });

    it('draws a clean finish in the updated color', async () => {
        table('tree', ['/media/Show']);
        requestJson.mockResolvedValue(answer({'/media/Show': {total: 2, finished: 2, failed: 0}}, {active: false}));
        trackFolderTaskJob('7');
        await settle();
        const drawn = badge('/media/Show');
        expect(drawn.className).toBe('badge badge--sm badge--accent-highlight folder-file-count');
        expect(drawn.getAttribute('data-tooltip')).toBe('Edit Tracks finished 2 of the 2 files it runs on under this folder.');
    });

    it('says how many files a run that ended early left', async () => {
        table();
        requestJson.mockResolvedValue(answer({'/media/Show/Season 01': {total: 5, finished: 2, failed: 0}}, {active: false}));
        trackFolderTaskJob('7');
        await settle();
        const drawn = badge('/media/Show/Season 01');
        expect(drawn.className).toContain('badge--danger');
        expect(drawn.getAttribute('data-tooltip')).toContain('The run ended before it reached the other 3.');
    });

    /** A fast run finishes many files a second, and the page asks at a steady rate. */
    it('asks at most once every 2 s for a run', async () => {
        table();
        requestJson.mockResolvedValue(answer({}));
        trackFolderTaskJob('7');
        await settle();
        trackFolderTaskJob('7');
        trackFolderTaskJob('7');
        await settle();
        expect(requestJson).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(2000);
        expect(requestJson).toHaveBeenCalledTimes(2);
    });

    it('ignores the progress of a run it does not follow', async () => {
        table();
        requestJson.mockResolvedValue(answer({}));
        noteFolderTaskJobProgress('8', {active: true});
        await settle();
        expect(requestJson).not.toHaveBeenCalled();
        expect(trackedJobs.has('8')).toBe(false);
    });

    it('says whether the folders show how far a run is, which they do from its first file until it ends', async () => {
        table();
        expect(runShowsFolderTotals(46)).toBe(false);
        requestJson.mockResolvedValue(answer({'/media/Show/Season 01': {total: 3, finished: 1, failed: 0}}));
        trackFolderTaskJob('46');
        expect(runShowsFolderTotals(46)).toBe(true);
        await settle();
        expect(runShowsFolderTotals('46')).toBe(true);
        trackFolderTaskJob('46', {active: false});
        expect(runShowsFolderTotals(46)).toBe(false);

        requestJson.mockResolvedValue(answer({}, {too_large: true}));
        trackFolderTaskJob('47');
        await settle();
        expect(runShowsFolderTotals(47)).toBe(false);
    });

    /** The hub replays nothing a tab missed while its connection was down, the run's end included. */
    it('asks each followed run again when live updates open, and learns of an end it missed', async () => {
        table();
        initFolderTaskTotals();
        requestJson.mockResolvedValue(answer({'/media/Show/Season 01': {total: 3, finished: 1, failed: 0}}));
        trackFolderTaskJob('48');
        await settle();
        expect(runShowsFolderTotals(48)).toBe(true);

        requestJson.mockReset();
        requestJson.mockResolvedValue(answer({'/media/Show/Season 01': {total: 3, finished: 3, failed: 0}}, {active: false}));
        await vi.advanceTimersByTimeAsync(2000);
        expect(requestJson).not.toHaveBeenCalled();
        document.body.dispatchEvent(new CustomEvent('live-updates-opened', {bubbles: true}));
        await settle();
        expect(requestJson).toHaveBeenCalledTimes(1);
        expect(runShowsFolderTotals(48)).toBe(false);
        expect(badge('/media/Show/Season 01')).not.toBeNull();
    });

    it('stops asking for a run too large to total', async () => {
        table();
        requestJson.mockResolvedValue(answer({}, {too_large: true}));
        trackFolderTaskJob('7');
        await settle();
        trackFolderTaskJob('7');
        await vi.advanceTimersByTimeAsync(5000);
        expect(requestJson).toHaveBeenCalledTimes(1);
    });

    /** A new block and a tree folder's listing bring folder rows the last answer did not cover. */
    it('asks again for a folder row that arrived after the answer', async () => {
        table();
        requestJson.mockResolvedValue(answer({'/media/Show/Season 01': {total: 1, finished: 1, failed: 0}}, {active: false}));
        trackFolderTaskJob('7');
        await settle();
        table('folder', ['/media/Show/Season 01', '/media/Show/Specials']);
        renderFolderTaskTotals();
        expect(badge('/media/Show/Season 01')).not.toBeNull();
        await vi.advanceTimersByTimeAsync(2000);
        expect(requestJson).toHaveBeenCalledTimes(2);
        expect(requestJson.mock.calls[1][1].json.folders).toEqual(['/media/Show/Season 01', '/media/Show/Specials']);
    });

    it('asks again for a folder that left with the run and came back after it ended', async () => {
        table();
        requestJson.mockResolvedValueOnce(answer({'/media/Show/Season 01': {total: 5, finished: 0, failed: 0}}));
        trackFolderTaskJob('7');
        await settle();

        table('folder', ['/media/Show/Season 02']);
        requestJson.mockResolvedValueOnce(answer({}, {active: false}));
        noteFolderTaskJobProgress('7', {active: false});
        await vi.advanceTimersByTimeAsync(2000);

        table();
        requestJson.mockResolvedValueOnce(answer({'/media/Show/Season 01': {total: 5, finished: 5, failed: 0}}, {active: false}));
        renderFolderTaskTotals();
        expect(badge('/media/Show/Season 01')).toBeNull();
        await vi.advanceTimersByTimeAsync(2000);
        expect(badge('/media/Show/Season 01')?.textContent).toContain('5 of 5');
    });

    it('shows the newest run that holds a folder', async () => {
        table();
        requestJson.mockResolvedValueOnce(answer({'/media/Show/Season 01': {total: 1, finished: 1, failed: 0}}, {active: false}));
        trackFolderTaskJob('7');
        await settle();
        requestJson.mockResolvedValueOnce(answer({'/media/Show/Season 01': {total: 4, finished: 0, failed: 0}}, {task_label: 'Convert to MKV'}));
        trackFolderTaskJob('8');
        await settle();
        expect(badge('/media/Show/Season 01').textContent.trim()).toBe('Convert to MKV 0 of 4');
    });

    /** A scan names files in its file.status events and keeps no file list. */
    it('stops following a run that keeps no file list', async () => {
        table();
        requestJson.mockResolvedValue(answer({}, {holds_files: false}));
        trackFolderTaskJob('9');
        await settle();
        expect(trackedJobs.has('9')).toBe(false);
        trackFolderTaskJob('9');
        await vi.advanceTimersByTimeAsync(5000);
        expect(requestJson).toHaveBeenCalledTimes(1);
    });

    /** A launch asks before the run has listed its files. */
    it('keeps following a run this page launched before it lists its files', async () => {
        table();
        requestJson.mockResolvedValueOnce(answer({}, {holds_files: false}));
        trackFolderTaskJob('7', {launched: true});
        await settle();
        requestJson.mockResolvedValueOnce(answer({'/media/Show/Season 01': {total: 2, finished: 1, failed: 0}}));
        trackFolderTaskJob('7');
        await vi.advanceTimersByTimeAsync(2000);
        expect(badge('/media/Show/Season 01').textContent.trim()).toBe('Edit Tracks 1 of 2');
    });

    it('draws nothing when the request fails', async () => {
        table();
        requestJson.mockResolvedValue({ok: false, status: 500, message: 'Failed', data: null});
        trackFolderTaskJob('7');
        await settle();
        expect(badge('/media/Show/Season 01')).toBeNull();
    });
});
