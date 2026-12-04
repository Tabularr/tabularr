/**
 * Tests for field-population.js. The empty-field hint markers.
 *
 * Mirrors: web/assets/js/app/field-population.js
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { appState } from 'app/state';
import {
    isFieldEmpty,
    decorateFieldOption,
    refreshMarkersWhenIdle,
} from 'app/field-population';
import * as fieldPopulation from 'app/field-population';

const EMPTY_CLASS = 'combobox-option--empty';

beforeEach(() => {
    appState.fieldPopulation = {};
    appState._fieldPopulationFetching = new Set();
});

describe('isFieldEmpty()', () => {
    it('only returns true when the map positively says false', () => {
        expect(isFieldEmpty('video.format')).toBe(false); // unknown ⇒ unmarked
        appState.fieldPopulation['video.format'] = false;
        expect(isFieldEmpty('video.format')).toBe(true);
        appState.fieldPopulation['video.format'] = true;
        expect(isFieldEmpty('video.format')).toBe(false);
    });
});

describe('source/group options are never decorated', () => {
    // The hint is on FIELD options only: the source combobox
    // already carries a per-source family icon, and a second glyph on the same
    // row reads as clutter.
    it('exports no group/source decorator at all', () => {
        expect(fieldPopulation.decorateGroupOption).toBeUndefined();
        expect(fieldPopulation.decorateSourceOption).toBeUndefined();
    });

    /**
     * And no group-level lookup either. `isGroupEmpty()` was the client half of the
     * eager `groupPresence` payload probe that cost 533ms on every /media render; it was
     * removable precisely BECAUSE no source option is ever decorated. If this export
     * comes back, so has the render-path cost.
     */
    it('exports no group-level emptiness lookup', () => {
        expect(fieldPopulation.isGroupEmpty).toBeUndefined();
    });
});

describe('decorateFieldOption()', () => {
    it('marks a field the population map reports empty', () => {
        appState.fieldPopulation = { 'video.encoded_date': false, 'video.format': true };

        const empty = decorateFieldOption({ value: 'encoded_date', label: 'Encoded Date' }, 'video.encoded_date');
        expect(empty.icon).toBeTruthy();
        expect(empty.optClass).toContain(EMPTY_CLASS);
        expect(empty.title).toContain('No data');

        const populated = decorateFieldOption({ value: 'format', label: 'Format' }, 'video.format');
        expect(populated.optClass).toBeUndefined();
    });

    it('marks every field of an empty group once its map arrives', () => {
        // What tier 1 used to shortcut: the lazy fetch reports the same all-empty
        // verdicts for a group with no rows, so each field still gets marked.
        appState.fieldPopulation = { 'mediamanager_title.tags': false, 'mediamanager_title.genres': false };
        expect(decorateFieldOption({ value: 'tags', label: 'Tags' }, 'mediamanager_title.tags').optClass).toContain(EMPTY_CLASS);
        expect(decorateFieldOption({ value: 'genres', label: 'Genres' }, 'mediamanager_title.genres').optClass).toContain(EMPTY_CLASS);
    });

    it('leaves an unknown / not-yet-fetched field untouched', () => {
        const opt = decorateFieldOption({ value: 'format', label: 'Format' }, 'video.format');
        expect(opt.icon).toBeUndefined();
        expect(opt.optClass).toBeUndefined();
        expect(opt.title).toBeUndefined();
    });

    it('preserves an existing optClass when adding the empty marker', () => {
        appState.fieldPopulation = { 'video.format': false };
        const opt = decorateFieldOption({ value: 'format', label: 'Format', optClass: 'pre-existing' }, 'video.format');
        expect(opt.optClass).toContain('pre-existing');
        expect(opt.optClass).toContain(EMPTY_CLASS);
    });
});

describe('ensureGroupFieldPopulation()', () => {
    // The fetch queue + single-flight latch live in module-level state, so each
    // test gets a fresh module (a never-resolving fetch in one test would
    // otherwise strand the latch for the next).
    let ensureGroupFieldPopulation;

    beforeEach(async () => {
        vi.resetModules();
        ensureGroupFieldPopulation = (await import('app/field-population')).ensureGroupFieldPopulation;
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('fetches once, merges the map, and calls onLoaded', async () => {
        const fetchMock = vi.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ ok: true, data: { 'video.format': true, 'video.encoded_date': false } }),
        }));
        vi.stubGlobal('fetch', fetchMock);

        const onLoaded = vi.fn();
        ensureGroupFieldPopulation('video', onLoaded);
        await new Promise((r) => setTimeout(r, 0));

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0][0]).toContain('group=video');
        expect(appState.fieldPopulation['video.format']).toBe(true);
        expect(appState.fieldPopulation['video.encoded_date']).toBe(false);
        expect(onLoaded).toHaveBeenCalledTimes(1);
    });

    it("asks nothing about a run's recorded values, which no table holds", () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);

        ensureGroupFieldPopulation('task_result', () => {});
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('does not re-fetch an already-fetched group', () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
        appState.fieldPopulation = { 'video.format': true };

        ensureGroupFieldPopulation('video', () => {});
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('guards against a concurrent double-fetch of the same group', () => {
        const fetchMock = vi.fn(() => new Promise(() => {})); // never resolves
        vi.stubGlobal('fetch', fetchMock);

        ensureGroupFieldPopulation('video', () => {});
        ensureGroupFieldPopulation('video', () => {});
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('treats an uninitialized fieldPopulation map as "not fetched" instead of throwing', () => {
        // Regression: isGroupFetched() called Object.keys(appState.fieldPopulation)
        // unguarded. Its sibling isFieldEmpty uses ?.. so a nullish map turned
        // every builder render into a TypeError.
        const fetchMock = vi.fn(() => new Promise(() => {}));
        vi.stubGlobal('fetch', fetchMock);
        appState.fieldPopulation = undefined;

        expect(() => ensureGroupFieldPopulation('video', () => {})).not.toThrow();
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });
});

describe('ensureGroupFieldPopulation() serialization (Phase 2)', () => {
    let fetchMock;
    let ensureGroupFieldPopulation;
    /** Resolves the in-flight fetch's response promise. */
    let resolveFirst;

    beforeEach(async () => {
        // Each test needs a fresh module so the module-level fetch queue and the
        // single-flight latch start empty.
        vi.resetModules();
        ensureGroupFieldPopulation = (await import('app/field-population')).ensureGroupFieldPopulation;

        fetchMock = vi.fn(() => new Promise((resolve) => {
            resolveFirst = () => resolve({
                ok: true,
                json: () => Promise.resolve({ ok: true, data: { 'a.x': true } }),
            });
        }));
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('issues only one fetch immediately when several groups are requested at once', () => {
        ensureGroupFieldPopulation('a', () => {});
        ensureGroupFieldPopulation('b', () => {});
        ensureGroupFieldPopulation('c', () => {});

        // Exactly one in flight; b and c are queued behind it.
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0][0]).toContain('group=a');
    });

    it('starts the next queued fetch only after the in-flight one resolves', async () => {
        const onLoadedB = vi.fn();
        ensureGroupFieldPopulation('a', () => {});
        ensureGroupFieldPopulation('b', onLoadedB);

        expect(fetchMock).toHaveBeenCalledTimes(1); // still just a
        resolveFirst();
        await new Promise((r) => setTimeout(r, 0));

        // b's fetch started only after a settled.
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(fetchMock.mock.calls[1][0]).toContain('group=b');
    });

    it('fires each group onLoaded once after its data merges', async () => {
        // Give each group a distinct resolving fetch so both onLoaded callbacks run.
        vi.unstubAllGlobals();
        const responses = {
            a: { ok: true, json: () => Promise.resolve({ ok: true, data: { 'a.x': true } }) },
            b: { ok: true, json: () => Promise.resolve({ ok: true, data: { 'b.x': false } }) },
        };
        vi.stubGlobal('fetch', vi.fn((url) => Promise.resolve(url.includes('group=a') ? responses.a : responses.b)));

        const onLoadedA = vi.fn();
        const onLoadedB = vi.fn();
        ensureGroupFieldPopulation('a', onLoadedA);
        ensureGroupFieldPopulation('b', onLoadedB);
        await new Promise((r) => setTimeout(r, 10));

        expect(onLoadedA).toHaveBeenCalledTimes(1);
        expect(onLoadedB).toHaveBeenCalledTimes(1);
    });

    it('does not enqueue a group already queued behind the in-flight fetch', () => {
        ensureGroupFieldPopulation('a', () => {});
        ensureGroupFieldPopulation('b', () => {});
        ensureGroupFieldPopulation('b', () => {}); // duplicate. Already queued

        expect(fetchMock).toHaveBeenCalledTimes(1); // a in flight, b queued once
    });

    it('advances the queue even when the in-flight fetch rejects', async () => {
        // b resolves so we can observe its onLoaded firing after a's rejection.
        vi.unstubAllGlobals();
        vi.stubGlobal('fetch', vi.fn((url) =>
            url.includes('group=a')
                ? Promise.reject(new Error('boom'))
                : Promise.resolve({ ok: true, json: () => Promise.resolve({ ok: true, data: { 'b.x': true } }) })
        ));

        const onLoadedB = vi.fn();
        ensureGroupFieldPopulation('a', () => {});
        ensureGroupFieldPopulation('b', onLoadedB);
        await new Promise((r) => setTimeout(r, 10));

        // a failed silently (no throw) and b still ran. The queue advanced.
        expect(onLoadedB).toHaveBeenCalledTimes(1);
    });
});

describe('refreshMarkersWhenIdle()', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('runs the render fn when no dropdown is open', () => {
        const renderFn = vi.fn();
        refreshMarkersWhenIdle(renderFn);
        expect(renderFn).toHaveBeenCalledTimes(1);
    });

    it('skips the render fn while a dropdown is open', () => {
        const open = document.createElement('div');
        open.className = 'combobox is-open';
        document.body.appendChild(open);

        const renderFn = vi.fn();
        refreshMarkersWhenIdle(renderFn);
        expect(renderFn).not.toHaveBeenCalled();
    });

    it('skips the render fn while an icon picker is open, and runs it once the picker is hidden', () => {
        // The picker is mounted on <body>, outside the rows, and a render destroys it with
        // the trigger row that owns it.
        document.body.innerHTML = '<div class="popover popover--fixed icon-picker-panel"></div>';
        const panel = /** @type {HTMLElement} */ (document.querySelector('.icon-picker-panel'));

        const renderFn = vi.fn();
        refreshMarkersWhenIdle(renderFn);
        expect(renderFn).not.toHaveBeenCalled();

        panel.hidden = true;
        refreshMarkersWhenIdle(renderFn);
        expect(renderFn).toHaveBeenCalledTimes(1);
    });

    it('skips the render fn while a row color popover is open, and runs it once the popover is hidden', () => {
        document.body.innerHTML = '<div class="style-builder-row"><div class="popover color-popover"></div></div>';
        const popover = /** @type {HTMLElement} */ (document.querySelector('.color-popover'));

        const renderFn = vi.fn();
        refreshMarkersWhenIdle(renderFn);
        expect(renderFn).not.toHaveBeenCalled();

        popover.hidden = true;
        refreshMarkersWhenIdle(renderFn);
        expect(renderFn).toHaveBeenCalledTimes(1);
    });

    it('skips the render fn while a token field menu is open, and runs it once the menu is hidden', () => {
        document.body.innerHTML = '<div class="token-field"><div class="menu token-field-menu"></div></div>';
        const menu = /** @type {HTMLElement} */ (document.querySelector('.token-field-menu'));

        const renderFn = vi.fn();
        refreshMarkersWhenIdle(renderFn);
        expect(renderFn).not.toHaveBeenCalled();

        menu.hidden = true;
        refreshMarkersWhenIdle(renderFn);
        expect(renderFn).toHaveBeenCalledTimes(1);
    });

    it('skips the render fn while a token field holds the focus with its menu closed', () => {
        document.body.innerHTML = '<div class="token-field"><input class="token-field-text"><div class="token-field-menu" hidden></div></div><input id="elsewhere">';
        const text = /** @type {HTMLInputElement} */ (document.querySelector('.token-field-text'));

        const renderFn = vi.fn();
        text.focus();
        refreshMarkersWhenIdle(renderFn);
        expect(renderFn).not.toHaveBeenCalled();

        /** @type {HTMLInputElement} */ (document.getElementById('elsewhere')).focus();
        refreshMarkersWhenIdle(renderFn);
        expect(renderFn).toHaveBeenCalledTimes(1);
    });
});
