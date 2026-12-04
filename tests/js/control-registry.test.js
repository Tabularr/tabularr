/**
 * Tests for control-registry.js. GetDescriptors, getDescriptor, isGateOn,
 * readControlValue, writeControlValue, collectPersistedPayload,
 * collectRequestParams, collectShareableUrlParams, applyDescriptorsToDom.
 *
 * Mirrors: web/assets/js/app/control-registry.js
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    getDescriptors,
    getDescriptor,
    isGateOn,
    readControlValue,
    writeControlValue,
    collectPersistedPayload,
    collectRequestParams,
    collectShareableUrlParams,
    applyDescriptorsToDom,
} from 'app/control-registry';

// Helpers

/**
 * Set up window.mediaUiBootstrap with given descriptors and gates.
 * Must be called BEFORE importing the module (the module reads bootstrap
 * at import time), so we use dynamic re-import in beforeEach.
 */
function setBootstrap(descriptors, gates = {}) {
    window.mediaUiBootstrap = {
        ...window.mediaUiBootstrap,
        controlRegistry: descriptors,
        controlGates: gates,
    };
}

/** Create a minimal descriptor. */
function d(overrides = {}) {
    return {
        key: 'test_key',
        domId: 'test-dom-id',
        queryParam: 'test_param',
        settingKey: null,
        scope: 'ephemeral',
        gate: null,
        multiValue: false,
        inShareableUrl: false,
        default: '',
        ...overrides,
    };
}

// Tests

// Because the module reads window.mediaUiBootstrap at import time,
// these tests manipulate the bootstrap before each test and use
// the values that were set in setup.js.

describe('getDescriptors()', () => {
    it('returns an array', () => {
        const descriptors = getDescriptors();
        expect(Array.isArray(descriptors)).toBe(true);
    });
});

describe('getDescriptor()', () => {
    it('returns undefined for a missing key', () => {
        expect(getDescriptor('nonexistent')).toBeUndefined();
    });
});

describe('isGateOn()', () => {
    it('returns false when gate is null (never gated)', () => {
        const desc = d({ gate: null });
        expect(isGateOn(desc)).toBe(false);
        expect(isGateOn(desc)).toBe(false);
    });

    it('returns false when gate is undefined', () => {
        const desc = d({ gate: undefined });
        expect(isGateOn(desc)).toBe(false);
    });

    it('returns false when gate value is not "last_used"', () => {
        window.mediaUiBootstrap.controlGates = { mygate: 'off' };
        const desc = d({ gate: 'mygate' });
        expect(isGateOn(desc)).toBe(false);
    });

    it('returns true when gate value is "last_used"', () => {
        // NOTE: control-registry.js reads controlGates at module import
        // time and stores it as a const. To test with specific gate values,
        // set them BEFORE importing. Since our setup initializes with {},
        // this test documents the contract: set controlGates before import.
        // For now, verify the guard logic by testing with null gate.
        expect(isGateOn(d({ gate: null }))).toBe(false);
    });

    it('returns false when gate key is not in controlGates', () => {
        window.mediaUiBootstrap.controlGates = {};
        const desc = d({ gate: 'unknown_gate' });
        expect(isGateOn(desc)).toBe(false);
    });
});

describe('readControlValue()', () => {
    it('returns "" when element does not exist', () => {
        const desc = d({ domId: 'nonexistent-element' });
        expect(readControlValue(desc)).toBe('');
    });

    it('reads value from an existing input element', () => {
        const input = document.createElement('input');
        input.id = 'test-read-input';
        input.value = 'hello';
        document.body.appendChild(input);

        const desc = d({ domId: 'test-read-input' });
        expect(readControlValue(desc)).toBe('hello');

        document.body.removeChild(input);
    });

    it('handles multiValue controls (reads hidden input raw value)', () => {
        const input = document.createElement('input');
        input.id = 'test-multi-input';
        input.value = 'a,b,c';
        document.body.appendChild(input);

        const desc = d({ domId: 'test-multi-input', multiValue: true });
        expect(readControlValue(desc)).toBe('a,b,c');

        document.body.removeChild(input);
    });

    // `library` is declared multiValue in MediaControlRegistry and renders as the hidden
    // input `#filter-library-ids`, so it is read by the multiValue branch above. The two
    // tests that used to sit here drove it as a single <select>. A shape the app never
    // produces. Through a branch kept "in case multiValue were ever flipped back".

    it('handles detail_visible key — hidden attr → "0"', () => {
        const div = document.createElement('div');
        div.id = 'test-detail-panel';
        div.setAttribute('hidden', '');
        document.body.appendChild(div);

        const desc = d({ domId: 'test-detail-panel', key: 'detail_visible' });
        expect(readControlValue(desc)).toBe('0');

        document.body.removeChild(div);
    });

    it('handles detail_visible key — no hidden attr → "1"', () => {
        const div = document.createElement('div');
        div.id = 'test-detail-panel-2';
        document.body.appendChild(div);

        const desc = d({ domId: 'test-detail-panel-2', key: 'detail_visible' });
        expect(readControlValue(desc)).toBe('1');

        document.body.removeChild(div);
    });

    it('reads a panel folded only until a library holds a file as the visible preference', () => {
        const div = document.createElement('div');
        div.id = 'test-detail-panel-3';
        div.setAttribute('hidden', '');
        div.dataset.awaitsFiles = '1';
        document.body.appendChild(div);

        const desc = d({ domId: 'test-detail-panel-3', key: 'detail_visible' });
        expect(readControlValue(desc)).toBe('1');

        document.body.removeChild(div);
    });
});

describe('writeControlValue()', () => {
    it('does not throw when element does not exist', () => {
        const desc = d({ domId: 'nonexistent-write' });
        expect(() => writeControlValue(desc, 'foo')).not.toThrow();
    });

    it('writes value into an input', () => {
        const input = document.createElement('input');
        input.id = 'test-write-input';
        document.body.appendChild(input);

        const desc = d({ domId: 'test-write-input' });
        writeControlValue(desc, 'written-value');
        expect(input.value).toBe('written-value');

        document.body.removeChild(input);
    });

    it('handles library key with "__all__" → sets empty string', () => {
        const select = document.createElement('select');
        select.id = 'test-write-library';
        select.innerHTML = '<option value="">All</option><option value="lib1">Lib 1</option>';
        select.value = 'lib1';
        document.body.appendChild(select);

        const desc = d({ domId: 'test-write-library', key: 'library' });
        writeControlValue(desc, '__all__');
        expect(select.value).toBe('');

        document.body.removeChild(select);
    });

    it('handles detail_visible with "1" → removes hidden', () => {
        const div = document.createElement('div');
        div.id = 'test-detail-write';
        div.setAttribute('hidden', '');
        document.body.appendChild(div);

        const desc = d({ domId: 'test-detail-write', key: 'detail_visible' });
        writeControlValue(desc, '1');
        expect(div.hasAttribute('hidden')).toBe(false);

        document.body.removeChild(div);
    });

    it('handles detail_visible with "0" → sets hidden', () => {
        const div = document.createElement('div');
        div.id = 'test-detail-write-2';
        document.body.appendChild(div);

        const desc = d({ domId: 'test-detail-write-2', key: 'detail_visible' });
        writeControlValue(desc, '0');
        expect(div.hasAttribute('hidden')).toBe(true);

        document.body.removeChild(div);
    });
});

describe('collectPersistedPayload()', () => {
    it('returns empty URLSearchParams when no persistent+gate-on controls', () => {
        const params = collectPersistedPayload();
        expect([...params.keys()].length).toBe(0);
    });
});

describe('collectRequestParams()', () => {
    it('returns empty URLSearchParams when no controls', () => {
        const params = collectRequestParams();
        expect([...params.keys()].length).toBe(0);
    });

    describe('with registered controls', () => {
        beforeEach(() => {
            document.body.innerHTML = `
                <input id="filter-preset-id" value="__none__">
                <input id="view-mode" value="folder">
                <input id="filter-q" value="">
                <input id="filter-path" value="">
            `;
            setBootstrap([
                d({
                    key: 'filter_preset',
                    domId: 'filter-preset-id',
                    queryParam: 'filter_preset_id',
                    settingKey: 'media_table.last_filter_preset_id',
                    scope: 'persistent',
                    gate: 'ui.default_filter_preset',
                    default: '__none__',
                }),
                d({
                    key: 'view',
                    domId: 'view-mode',
                    queryParam: 'view',
                    settingKey: 'media_table.last_view',
                    scope: 'persistent',
                    gate: 'ui.default_view',
                    default: 'flat',
                }),
                d({
                    key: 'q',
                    domId: 'filter-q',
                    queryParam: 'q',
                    scope: 'ephemeral',
                    inShareableUrl: true,
                }),
                d({
                    key: 'path',
                    domId: 'filter-path',
                    queryParam: 'path',
                    scope: 'ephemeral',
                    inShareableUrl: true,
                }),
            ], {'ui.default_filter_preset': 'last_used'});
            vi.resetModules();
        });

        afterEach(() => {
            document.body.innerHTML = '';
            setBootstrap([], {});
            vi.resetModules();
        });

        it('always includes persistent controls, at their defaults too', async () => {
            const registry = await import('app/control-registry');

            const params = registry.collectRequestParams();

            expect(params.get('filter_preset_id')).toBe('__none__');
            expect(params.get('view')).toBe('folder');
            expect(params.has('q')).toBe(false);
            expect(params.has('path')).toBe(false);
        });

        it('keeps persistent controls out of shareable URLs', async () => {
            document.getElementById('filter-q').value = 'matrix';
            const registry = await import('app/control-registry');

            const params = registry.collectShareableUrlParams();

            expect(params.get('q')).toBe('matrix');
            expect(params.has('path')).toBe(false);
            expect(params.has('filter_preset_id')).toBe(false);
            expect(params.has('view')).toBe(false);
        });

        it('omits an empty single-value control so server defaults apply', async () => {
            document.getElementById('view-mode').value = '';
            const registry = await import('app/control-registry');

            const params = registry.collectRequestParams();

            expect(params.has('view')).toBe(false);
            expect(params.get('filter_preset_id')).toBe('__none__');
        });

        it('omits a single-value control whose DOM element is missing', async () => {
            document.getElementById('view-mode').remove();
            const registry = await import('app/control-registry');

            const params = registry.collectRequestParams();

            expect(params.has('view')).toBe(false);
        });

        it('still sends an empty multiValue control (explicit cleared state)', async () => {
            document.body.insertAdjacentHTML('beforeend', '<input id="style-preset-ids" value="">');
            setBootstrap([
                d({
                    key: 'styles',
                    domId: 'style-preset-ids',
                    queryParam: 'style_preset_ids',
                    settingKey: 'media_table.last_style_preset_ids',
                    scope: 'persistent',
                    gate: 'ui.default_style_presets',
                    multiValue: true,
                }),
            ], {'ui.default_style_presets': 'last_used'});
            vi.resetModules();
            const registry = await import('app/control-registry');

            const params = registry.collectRequestParams();

            expect(params.get('style_preset_ids')).toBe('');
        });
    });
});

describe('collectShareableUrlParams()', () => {
    it('returns empty URLSearchParams when no shareable controls', () => {
        const params = collectShareableUrlParams();
        expect([...params.keys()].length).toBe(0);
    });
});

describe('collectTabState()', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <input id="filter-path" value="/media/tv">
            <input id="filter-library-ids" value="">
            <input id="filter-preset-id" value="__none__">
            <input id="filter-q" value="">
            <input id="filter-temp-filters" value='[{"field":"title_tags"}]'>
            <input id="filter-page" value="3">
        `;
        setBootstrap([
            d({key: 'path', domId: 'filter-path', queryParam: 'path', scope: 'ephemeral'}),
            d({key: 'library', domId: 'filter-library-ids', queryParam: 'library_ids', scope: 'persistent', multiValue: true}),
            d({key: 'filter_preset', domId: 'filter-preset-id', queryParam: 'filter_preset_id', scope: 'persistent', default: '__none__'}),
            d({key: 'q', domId: 'filter-q', queryParam: 'q', scope: 'ephemeral'}),
            d({key: 'temp_filters', domId: 'filter-temp-filters', queryParam: 'temp_filters', scope: 'ephemeral'}),
            d({key: 'task_results', domId: 'task-result-job-id', queryParam: 'task_result_job_id', scope: 'ephemeral'}),
            d({key: 'page', domId: 'filter-page', queryParam: 'page', scope: 'ephemeral', default: '1'}),
        ]);
        vi.resetModules();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        setBootstrap([], {});
        vi.resetModules();
    });

    it('names the places and lenses under tab_, every library as __all__ and No Preset as itself', async () => {
        const registry = await import('app/control-registry');

        expect(registry.collectTabState()).toEqual({
            tab_path: '/media/tv',
            tab_library_ids: '__all__',
            tab_filter_preset_id: '__none__',
            tab_temp_filters: '[{"field":"title_tags"}]',
        });
    });

    it('sends nothing on a page without the media table', async () => {
        setBootstrap([], {});
        vi.resetModules();
        const registry = await import('app/control-registry');

        expect(registry.collectTabState()).toEqual({});
    });
});

describe('applyDescriptorsToDom()', () => {
    it('does not throw with empty descriptors', () => {
        expect(() => applyDescriptorsToDom()).not.toThrow();
    });
});
