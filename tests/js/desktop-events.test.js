/**
 * Which window a shell event is for.
 *
 * Mirrors: web/assets/js/app/desktop-events.js
 *
 * THE BUG THIS EXISTS FOR IS INVISIBLE WITH ONE WINDOW. Tauri filters events on the
 * LISTENER's declared target, and a listener that declares none is `EventTarget::Any`, which
 * short-circuits the emitter's filter. So `emit_to(one_label, …)` reaches every window in the
 * process anyway. With one window open that is indistinguishable from correct behavior; with
 * two, a drop on window A raised the Move/Copy question in window B as well.
 */

import {beforeEach, describe, expect, it, vi} from 'vitest';

import {currentWindowLabel, listenToThisWindow} from 'app/desktop-events';

/**
 * A shell that names its window the way the real runtime does, through the documented API.
 *
 * @param {string} label
 */
function shellLabeled(label) {
    const calls = [];

    return {
        calls,
        event: {
            listen: (/** @type {string} */ name, /** @type {Function} */ handler,
                /** @type {any} */ options) => {
                calls.push({name, handler, options});

                return Promise.resolve(() => {});
            },
        },
        webviewWindow: {getCurrentWebviewWindow: () => ({label})},
    };
}

beforeEach(() => {
    delete globalThis.__TAURI_INTERNALS__;
});

describe('the current window label', () => {
    it('reads the documented API first', () => {
        expect(currentWindowLabel(shellLabeled('win-3'))).toBe('win-3');
    });

    it('falls back to the window API', () => {
        const tauri = {window: {getCurrentWindow: () => ({label: 'main'})}};

        expect(currentWindowLabel(tauri)).toBe('main');
    });

    /**
     * The two APIs above are both built on this, and a runtime that injected only the
     * internals still has to be able to name its own window.
     */
    it('falls back to the runtime internals', () => {
        globalThis.__TAURI_INTERNALS__ = {metadata: {currentWebview: {label: 'win-2'}}};

        expect(currentWindowLabel({})).toBe('win-2');
    });

    it('is empty in a browser tab', () => {
        expect(currentWindowLabel(null)).toBe('');
        expect(currentWindowLabel(undefined)).toBe('');
        expect(currentWindowLabel({})).toBe('');
    });

    /**
     * A getter that throws is a source that cannot answer, not the end of the search. The
     * next one may well answer, and refusing here would cost the window its whole event feed.
     */
    it('walks past a source that throws', () => {
        const tauri = {
            webviewWindow: {getCurrentWebviewWindow: () => {throw new Error('no window');}},
            window: {getCurrentWindow: () => ({label: 'main'})},
        };

        expect(currentWindowLabel(tauri)).toBe('main');
    });

    /** An empty label is no answer at all, and must not be handed on as if it were one. */
    it('treats an empty or non-string label as no answer', () => {
        expect(currentWindowLabel(shellLabeled(''))).toBe('');
        expect(currentWindowLabel({webviewWindow: {getCurrentWebviewWindow: () => ({label: 7})}}))
            .toBe('');
    });
});

describe('listening for this window', () => {
    /**
     * THE WHOLE POINT. A bare string target becomes `{kind: "AnyLabel", label}` in the
     * runtime, which is the shape `emit_to(window.label(), …)` produces on the Rust side. Send
     * anything else, or nothing, and the listener is `Any` and hears every window's events.
     */
    it('declares this window as the target', () => {
        const tauri = shellLabeled('win-2');
        const handler = vi.fn();

        expect(listenToThisWindow(tauri, 'shell://drag-over', handler)).toBe(true);
        expect(tauri.calls).toEqual([
            {name: 'shell://drag-over', handler, options: {target: 'win-2'}},
        ]);
    });

    /**
     * A window that cannot name itself still gets its events. Refusing would take drag-in
     * and the quit answer away from it entirely; listening unscoped costs a duplicate in a
     * SECOND window, which is where the app was before any of this existed.
     */
    it('listens unscoped rather than not at all when the label is unknown', () => {
        const tauri = shellLabeled('');
        const handler = vi.fn();

        expect(listenToThisWindow(tauri, 'shell://drop', handler)).toBe(true);
        expect(tauri.calls).toEqual([{name: 'shell://drop', handler, options: undefined}]);
    });

    it('does nothing in a browser tab', () => {
        expect(listenToThisWindow(null, 'shell://drop', vi.fn())).toBe(false);
        expect(listenToThisWindow({event: {}}, 'shell://drop', vi.fn())).toBe(false);
    });
});
