/**
 * Tests for state.js: the appState reference.
 *
 * Mirrors: web/assets/js/app/state.js
 */

import { describe, it, expect, beforeEach } from 'vitest';

// Dynamic import so we can test the module after setup.
let stateModule;

beforeEach(async () => {
    // Reset appState on window so state.js picks it up fresh.
    // The module-level const reads window.appState; we re-import to
    // get a clean copy inside jsdom.
    stateModule = await import('app/state');
});

describe('appState export', () => {
    it('exports a non-null object', () => {
        expect(stateModule.appState).toBeDefined();
        expect(typeof stateModule.appState).toBe('object');
        expect(stateModule.appState).not.toBeNull();
    });
});
