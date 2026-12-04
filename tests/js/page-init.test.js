/**
 * Tests for page-init.js. GetPageId, registerPageInit, runPageInit.
 *
 * Mirrors: web/assets/js/app/page-init.js
 */

import { describe, it, expect, vi } from 'vitest';

// page-init is a pure module (no window.mediaUiBootstrap dependency),
// so we can import directly.
import { getPageId, registerPageInit, runPageInit } from 'app/page-init';

describe('getPageId()', () => {
    it('reads data-page from document.body', () => {
        document.body.setAttribute('data-page', 'settings');
        expect(getPageId()).toBe('settings');
    });

    it('returns "none" when data-page is missing', () => {
        document.body.removeAttribute('data-page');
        expect(getPageId()).toBe('none');
    });

    it('returns "none" when data-page is empty string', () => {
        document.body.setAttribute('data-page', '');
        expect(getPageId()).toBe('none');
    });
});

describe('registerPageInit()', () => {
    // Clean registry state between tests by re-importing the module.
    // Since the module-level Map persists across tests in the same file,
    // we test with unique page IDs to avoid interference.

    it('registers a function for a page', () => {
        const fn = vi.fn();
        registerPageInit('test-page-1', fn);

        // runPageInit won't fire unless current page matches.
        const originalPage = document.body.getAttribute('data-page') || '';
        document.body.setAttribute('data-page', 'test-page-1');
        runPageInit();
        document.body.setAttribute('data-page', originalPage);

        expect(fn).toHaveBeenCalledTimes(1);
    });

    it('registers multiple functions and fires them in order', () => {
        const calls = [];
        registerPageInit('test-page-2', () => calls.push(1));
        registerPageInit('test-page-2', () => calls.push(2));
        registerPageInit('test-page-2', () => calls.push(3));

        const originalPage = document.body.getAttribute('data-page') || '';
        document.body.setAttribute('data-page', 'test-page-2');
        runPageInit();
        document.body.setAttribute('data-page', originalPage);

        expect(calls).toEqual([1, 2, 3]);
    });

    it('does not fire functions for non-matching pages', () => {
        const fn = vi.fn();
        registerPageInit('test-page-3', fn);

        const originalPage = document.body.getAttribute('data-page') || '';
        document.body.setAttribute('data-page', 'different-page');
        runPageInit();
        document.body.setAttribute('data-page', originalPage);

        expect(fn).not.toHaveBeenCalled();
    });
});

describe('runPageInit()', () => {
    it('does not throw when no functions are registered', () => {
        document.body.setAttribute('data-page', 'empty-page');
        expect(() => runPageInit()).not.toThrow();
    });

    it('catches errors in one fn without breaking others', () => {
        const calls = [];
        registerPageInit('test-page-4', () => calls.push('first'));
        registerPageInit('test-page-4', () => { throw new Error('boom'); });
        registerPageInit('test-page-4', () => calls.push('third'));

        const originalPage = document.body.getAttribute('data-page') || '';
        document.body.setAttribute('data-page', 'test-page-4');

        // Should not throw
        expect(() => runPageInit()).not.toThrow();

        document.body.setAttribute('data-page', originalPage);

        // First and third should have run despite the error in second.
        expect(calls).toEqual(['first', 'third']);
    });
});
