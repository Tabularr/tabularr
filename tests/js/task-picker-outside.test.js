/**
 * Tests for task-picker-outside.js: the Outside Libraries half of the task picker's folder
 * step.
 *
 * The contracts are that the switch shows only while outside tasks are allowed, that a
 * folder is a launch target only after the server allowed it, and that an answer to an
 * older folder never overwrites the answer to the folder in the field now.
 *
 * Mirrors: web/assets/js/app/task-picker-outside.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {
    foldersScope,
    onOutsideChange,
    outsidePathChanged,
    outsideTarget,
    refreshOutsideAvailability,
    resetOutside,
    setFoldersScope,
} from 'app/task-picker-outside';

const MARKUP = `
    <div id="task-picker-folders-scope" hidden>
        <button data-folders-scope="libraries" aria-pressed="true"></button>
        <button data-folders-scope="outside" aria-pressed="false"></button>
    </div>
    <p id="task-picker-folders-intro"></p>
    <div id="task-picker-folders-picker"></div>
    <div id="task-picker-folders-outside" hidden>
        <input type="text" id="task-picker-outside-path">
        <p id="task-picker-outside-check" class="inline-status"></p>
    </div>`;

/** @type {Record<string, {ok: boolean, allowed: boolean, status: string, message: string}>} */
let answers = {};
/** @type {Array<() => void>} */
let held = [];
let holdAnswers = false;

function stubFetch() {
    vi.stubGlobal('fetch', vi.fn((url) => {
        const path = decodeURIComponent(String(url).split('path=')[1] || '');
        const body = answers[path] || {ok: false, allowed: true, status: 'refused', message: 'refused ' + path};
        const response = {ok: true, status: 200, json: () => Promise.resolve(body)};
        if (!holdAnswers) {
            return Promise.resolve(response);
        }
        return new Promise((resolve) => held.push(() => resolve(response)));
    }));
}

const check = () => document.getElementById('task-picker-outside-check');

beforeEach(() => {
    vi.useFakeTimers();
    document.body.innerHTML = MARKUP;
    answers = {'': {ok: false, allowed: true, status: 'empty', message: ''}};
    held = [];
    holdAnswers = false;
    stubFetch();
    onOutsideChange(() => {
    });
    resetOutside();
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('the scope switch', () => {
    it('shows only while outside tasks are allowed', async () => {
        await refreshOutsideAvailability();
        expect(document.getElementById('task-picker-folders-scope').hidden).toBe(false);

        answers[''] = {ok: false, allowed: false, status: 'empty', message: ''};
        setFoldersScope('outside');
        await refreshOutsideAvailability();

        expect(document.getElementById('task-picker-folders-scope').hidden).toBe(true);
        expect(foldersScope()).toBe('libraries');
    });

    it('swaps the library picker for the folder field', () => {
        setFoldersScope('outside');

        expect(document.getElementById('task-picker-folders-picker').hidden).toBe(true);
        expect(document.getElementById('task-picker-folders-outside').hidden).toBe(false);
        expect(document.querySelector('[data-folders-scope="outside"]').getAttribute('aria-pressed')).toBe('true');
        expect(document.querySelector('[data-folders-scope="libraries"]').getAttribute('aria-pressed')).toBe('false');
    });
});

describe('the folder check', () => {
    it('makes a folder the target only once the server allows it', async () => {
        answers['/downloads/Shows'] = {ok: true, allowed: true, status: 'create', message: 'Creates the work folder "Shows" at /downloads/Shows.'};
        const changes = vi.fn();
        onOutsideChange(changes);
        setFoldersScope('outside');

        outsidePathChanged('/downloads/Shows');
        expect(outsideTarget()).toBe('');

        await vi.runAllTimersAsync();

        expect(outsideTarget()).toBe('/downloads/Shows');
        expect(check().textContent).toBe('Creates the work folder "Shows" at /downloads/Shows.');
        expect(check().hidden).toBe(false);
        expect(check().classList.contains('inline-status--success')).toBe(true);
        expect(changes).toHaveBeenCalled();
    });

    it('shows a refusal and allows no target', async () => {
        setFoldersScope('outside');

        outsidePathChanged('/etc');
        await vi.runAllTimersAsync();

        expect(outsideTarget()).toBe('');
        expect(check().textContent).toBe('refused /etc');
        expect(check().classList.contains('inline-status--error')).toBe(true);
    });

    it('keeps only the answer to the folder in the field now', async () => {
        answers['/a'] = {ok: true, allowed: true, status: 'create', message: 'about a'};
        answers['/b'] = {ok: false, allowed: true, status: 'refused', message: 'about b'};
        holdAnswers = true;
        setFoldersScope('outside');

        outsidePathChanged('/a');
        await vi.advanceTimersByTimeAsync(400);
        outsidePathChanged('/b');
        await vi.advanceTimersByTimeAsync(400);
        held[1]();
        await vi.runAllTimersAsync();
        held[0]();
        await vi.runAllTimersAsync();

        expect(check().textContent).toBe('about b');
        expect(outsideTarget()).toBe('');
    });

    it('has no target while the libraries side is shown', async () => {
        answers['/downloads'] = {ok: true, allowed: true, status: 'create', message: 'ok'};
        setFoldersScope('outside');
        outsidePathChanged('/downloads');
        await vi.runAllTimersAsync();

        setFoldersScope('libraries');

        expect(outsideTarget()).toBe('');
    });

    it('is cleared when the picker opens again', async () => {
        answers['/downloads'] = {ok: true, allowed: true, status: 'create', message: 'ok'};
        setFoldersScope('outside');
        outsidePathChanged('/downloads');
        await vi.runAllTimersAsync();

        resetOutside();

        expect(foldersScope()).toBe('libraries');
        expect(document.getElementById('task-picker-outside-path').value).toBe('');
        expect(check().innerHTML).toBe('');
        setFoldersScope('outside');
        expect(outsideTarget()).toBe('');
    });
});
