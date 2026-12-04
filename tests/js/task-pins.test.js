/**
 * Tests for task-pins.js, the pinned task list the server owns and the page mirrors.
 *
 * Mirrors: web/assets/js/app/task-pins.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

const {toastError} = vi.hoisted(() => ({toastError: vi.fn()}));
vi.mock('app/toast', () => ({toast: {error: toastError, success: vi.fn()}}));

import {
    applyPinnedTasks,
    loadPinnedTasksFromBootstrap,
    onPinnedTasksChange,
    pinTask,
    reorderPinnedTasks,
    sortPinnedTasksAlphabetically,
    togglePinnedTask,
} from 'app/task-pins';

/** @param {unknown} json @param {boolean} [ok] */
function serverAnswers(json, ok = true) {
    vi.stubGlobal('fetch', vi.fn(async () => ({ok, json: async () => json})));
}

/** The fields of the form the last request posted. */
function postedFields() {
    const call = globalThis.fetch.mock.calls.at(-1);
    return {url: call[0], body: Object.fromEntries(/** @type {FormData} */ (call[1].body).entries())};
}

describe('task-pins', () => {
    beforeEach(() => {
        toastError.mockReset();
        applyPinnedTasks({order: 'alphabetical', task_keys: []});
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        delete window.mediaUiBootstrap.pinnedTasks;
    });

    it('reads the list the page was rendered with, in the order given', () => {
        window.mediaUiBootstrap.pinnedTasks = {order: 'custom', task_keys: ['b', 'a']};

        loadPinnedTasksFromBootstrap();

        expect(window.appState.pinnedTaskKeys).toEqual(['b', 'a']);
        expect(window.appState.pinnedTaskOrder).toBe('custom');
    });

    it('reads a missing or malformed list as no pins in alphabetical order', () => {
        applyPinnedTasks({order: 'sideways', task_keys: ['a', 7, null]});
        expect(window.appState.pinnedTaskKeys).toEqual(['a']);
        expect(window.appState.pinnedTaskOrder).toBe('alphabetical');

        applyPinnedTasks(undefined);
        expect(window.appState.pinnedTaskKeys).toEqual([]);
    });

    /** parseBootstrap() runs again on every table swap and reads the payload back. */
    it('writes each change back into the bootstrap payload', () => {
        applyPinnedTasks({order: 'custom', task_keys: ['x', 'y']});

        expect(window.mediaUiBootstrap.pinnedTasks).toEqual({order: 'custom', task_keys: ['x', 'y']});
    });

    it('tells the listeners only when the list changed', () => {
        const listener = vi.fn();
        onPinnedTasksChange(listener);

        applyPinnedTasks({order: 'alphabetical', task_keys: ['a']});
        applyPinnedTasks({order: 'alphabetical', task_keys: ['a']});
        applyPinnedTasks({order: 'custom', task_keys: ['a']});

        expect(listener).toHaveBeenCalledTimes(2);
    });

    it('pins through the server and takes the order it answers with', async () => {
        serverAnswers({ok: true, data: {order: 'alphabetical', task_keys: ['a', 'b']}});

        await pinTask('b');

        expect(postedFields().url).toBe('/ui/task-pins/pin');
        expect(postedFields().body.task_key).toBe('b');
        expect(window.appState.pinnedTaskKeys).toEqual(['a', 'b']);
    });

    it('unpins a pinned task when toggled', async () => {
        applyPinnedTasks({order: 'alphabetical', task_keys: ['a']});
        serverAnswers({ok: true, data: {order: 'alphabetical', task_keys: []}});

        await togglePinnedTask('a');

        expect(postedFields().url).toBe('/ui/task-pins/unpin');
        expect(window.appState.pinnedTaskKeys).toEqual([]);
    });

    it('keeps the list and says so when the server refuses', async () => {
        applyPinnedTasks({order: 'alphabetical', task_keys: ['a']});
        serverAnswers({ok: false, error: 'Task "z" cannot be pinned.'}, false);

        expect(await pinTask('z')).toBe(false);

        expect(window.appState.pinnedTaskKeys).toEqual(['a']);
        expect(toastError).toHaveBeenCalledWith('Task "z" cannot be pinned.');
    });

    it('shows a dragged order at once and sends it as one JSON field', async () => {
        applyPinnedTasks({order: 'alphabetical', task_keys: ['a', 'b']});
        let answer;
        vi.stubGlobal('fetch', vi.fn(() => new Promise((resolve) => {
            answer = resolve;
        })));

        const saving = reorderPinnedTasks(['b', 'a']);

        expect(window.appState.pinnedTaskKeys).toEqual(['b', 'a']);
        expect(window.appState.pinnedTaskOrder).toBe('custom');
        expect(JSON.parse(postedFields().body.task_keys)).toEqual(['b', 'a']);
        answer({ok: true, json: async () => ({ok: true, data: {order: 'custom', task_keys: ['b', 'a']}})});
        expect(await saving).toBe(true);
    });

    it('puts the previous order back when a dragged order cannot be saved', async () => {
        applyPinnedTasks({order: 'alphabetical', task_keys: ['a', 'b']});
        serverAnswers({ok: false, error: 'The pinned tasks could not be saved.'}, false);

        expect(await reorderPinnedTasks(['b', 'a'])).toBe(false);

        expect(window.appState.pinnedTaskKeys).toEqual(['a', 'b']);
        expect(window.appState.pinnedTaskOrder).toBe('alphabetical');
    });

    it('asks the server to sort alphabetically', async () => {
        applyPinnedTasks({order: 'custom', task_keys: ['b', 'a']});
        serverAnswers({ok: true, data: {order: 'alphabetical', task_keys: ['a', 'b']}});

        await sortPinnedTasksAlphabetically();

        expect(postedFields().url).toBe('/ui/task-pins/sort-alphabetically');
        expect(window.appState.pinnedTaskKeys).toEqual(['a', 'b']);
        expect(window.appState.pinnedTaskOrder).toBe('alphabetical');
    });
});
