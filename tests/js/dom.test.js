/**
 * Tests for dom.js. DOM element ID registry integrity.
 *
 * The `dom` object is the single source of truth for every stable element id
 * used by JS. A renamed element should break in exactly one place. These tests
 * lock in the registry shape so accidental renames, duplicates, or missing
 * entries are caught immediately.
 *
 * Mirrors: web/assets/js/app/dom.js
 */

import { describe, it, expect, beforeEach, vi } from 'vitest';

// Helpers

/**
 * Extracts the fixed getters, excluding methods that resolve dynamic IDs.
 * @param {object} domObj
 * @returns {string[]}
 */
function getterNames(domObj) {
    return Object.keys(domObj).filter(k => k !== 'controlEl' && k !== 'templateEl' && k !== 'templateCheckboxes' && typeof domObj[k] === 'function');
}

/**
 * Collect all known element IDs that dom getters resolve to.
 * Returns a Map of id → [getterName, ...] for duplicate detection.
 * @param {object} domObj
 * @returns {Map<string, string[]>}
 */
function collectDomIds(domObj) {
    /** @type {Map<string, string[]>} */
    const ids = new Map();
    for (const name of getterNames(domObj)) {
        const fnStr = String(domObj[name]);
        const match = fnStr.match(/getElementById\("([^"]+)"\)/);
        if (match) {
            const id = match[1];
            const existing = ids.get(id) || [];
            existing.push(name);
            ids.set(id, existing);
        }
    }
    return ids;
}

/** @type {object} */
let dom;

beforeEach(async () => {
    // Reset modules so each test/block can set up bootstrap before import.
    vi.resetModules();
});

// Shape & structure

describe('dom registry shape', () => {
    beforeEach(async () => {
        dom = (await import('app/dom')).dom;
    });

    it('is a non-null object', () => {
        expect(dom).toBeDefined();
        expect(typeof dom).toBe('object');
        expect(dom).not.toBeNull();
    });

    it('every getter property (except controlEl) is a function', () => {
        const nonFunctions = Object.entries(dom)
            .filter(([, v]) => typeof v !== 'function')
            .map(([k]) => k);
        expect(nonFunctions).toEqual([]);
    });

    it('every getter is a zero-argument function (arrow, no params)', () => {
        for (const name of getterNames(dom)) {
            expect(dom[name]).toHaveLength(0);
        }
    });

    it('every getter body contains a getElementById call', () => {
        const bad = [];
        for (const name of getterNames(dom)) {
            const fnStr = String(dom[name]);
            if (!fnStr.includes('getElementById(')) {
                bad.push(name);
            }
        }
        expect(bad).toEqual([]);
    });

    it('controlEl is a function', () => {
        expect(typeof dom.controlEl).toBe('function');
    });
});

// ID uniqueness

describe('dom ID uniqueness', () => {
    beforeEach(async () => {
        dom = (await import('app/dom')).dom;
    });

    it('no two getters resolve to the same element ID', () => {
        const ids = collectDomIds(dom);
        /** @type {string[]} */
        const duplicates = [];
        for (const [id, getters] of ids) {
            if (getters.length > 1) {
                duplicates.push(id + ' (used by: ' + getters.join(', ') + ')');
            }
        }
        expect(duplicates).toEqual([]);
    });
});

// ID naming conventions

describe('dom ID naming conventions', () => {
    beforeEach(async () => {
        dom = (await import('app/dom')).dom;
    });

    it('all element IDs use kebab-case', () => {
        const ids = collectDomIds(dom);
        /** @type {string[]} */
        const nonKebab = [];
        for (const id of ids.keys()) {
            if (!/^[a-z][a-z0-9-]*$/.test(id)) {
                nonKebab.push(id);
            }
        }
        expect(nonKebab).toEqual([]);
    });

    it('all IDs are non-empty', () => {
        const ids = collectDomIds(dom);
        for (const id of ids.keys()) {
            expect(id.length).toBeGreaterThan(0);
        }
    });

    it('has at least 90 known IDs (catches accidental mass deletion)', () => {
        const ids = collectDomIds(dom);
        expect(ids.size).toBeGreaterThanOrEqual(90);
    });
});

// controlEl resolution

describe('dom.controlEl()', () => {
    beforeEach(async () => {
        // Set up the bootstrap before importing so control-registry caches our
        // descriptors at module init time.
        window.mediaUiBootstrap = {
            ...window.mediaUiBootstrap,
            controlRegistry: [
                { key: 'view', domId: 'view-mode', queryParam: 'view', scope: 'ephemeral', gate: null, multiValue: false, inShareableUrl: true, default: 'table', settingKey: null },
                { key: 'library', domId: 'filter-library-ids', queryParam: 'library', scope: 'persistent', gate: 'ui.remember_library', multiValue: false, inShareableUrl: false, default: '__none__', settingKey: 'media_table.last_library' },
                { key: 'sort', domId: 'filter-sort', queryParam: 'sort', scope: 'transient', gate: null, multiValue: false, inShareableUrl: false, default: '', settingKey: null },
            ],
        };

        // Force re-import so control-registry picks up the updated bootstrap.
        vi.resetModules();
        dom = (await import('app/dom')).dom;
    });

    it('returns an element when the descriptor key exists and element is in DOM', () => {
        const el = document.createElement('select');
        el.id = 'view-mode';
        document.body.appendChild(el);

        const result = dom.controlEl('view');
        expect(result).toBe(el);

        document.body.removeChild(el);
    });

    it('returns null when the descriptor key exists but element is not in DOM', () => {
        const result = dom.controlEl('view');
        expect(result).toBeNull();
    });

    it('returns null for an unknown key', () => {
        const result = dom.controlEl('nonexistent-key');
        expect(result).toBeNull();
    });

    it('resolves library key to filter-library-ids element', () => {
        const el = document.createElement('select');
        el.id = 'filter-library-ids';
        document.body.appendChild(el);

        const result = dom.controlEl('library');
        expect(result).toBe(el);

        document.body.removeChild(el);
    });

    it('resolves sort key to filter-sort element', () => {
        const el = document.createElement('input');
        el.id = 'filter-sort';
        document.body.appendChild(el);

        const result = dom.controlEl('sort');
        expect(result).toBe(el);

        document.body.removeChild(el);
    });
});

// Runtime safety

describe('dom getter runtime safety', () => {
    beforeEach(async () => {
        // Reset to clean state with default bootstrap (from setup.js).
        vi.resetModules();
        dom = (await import('app/dom')).dom;
    });

    it('every getter can be called without throwing', () => {
        for (const name of getterNames(dom)) {
            expect(() => dom[name]()).not.toThrow();
        }
    });

    it('every getter returns null when no matching element exists in the DOM', () => {
        for (const name of getterNames(dom)) {
            const result = dom[name]();
            expect(result).toBeNull();
        }
    });

    it('every getter returns the matching element when it is in the DOM', () => {
        const ids = collectDomIds(dom);
        for (const [id, getters] of ids) {
            const el = document.createElement('div');
            el.id = id;
            document.body.appendChild(el);

            for (const getterName of getters) {
                const result = dom[getterName]();
                expect(result).toBe(el);
            }

            document.body.removeChild(el);
        }
    });
});

// Registry count

describe('dom registry count', () => {
    beforeEach(async () => {
        vi.resetModules();
        dom = (await import('app/dom')).dom;
    });

    it('has the expected number of getter entries (catches accidental additions/removals)', () => {
        // This count must be updated when DOM ids are added or removed.
        // It locks in the current size of the registry.
        const names = getterNames(dom);
        expect(names.length).toBe(127);
    });
});
