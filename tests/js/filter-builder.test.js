import {openBuilderFromFixture} from "./builder-catalog-fixture";
/**
 * Host-level tests for filter-builder.js preset plumbing and suggestion dispatch.
 */

import {describe, it, expect, beforeEach, vi, afterEach} from "vitest";
import {
    applyFilterBuilderAsTempFilter,
    fbLoadPresetIntoBuilder,
    fbNormalizeRule,
    openFilterBuilderWithRules,
    renderFilterBuilderRows,
    saveFilterPreset,
    duplicateSelectedFilterPreset,
    startNewFilterPreset,
} from "app/filter-builder";
import {createComboBox} from "app/combobox";
import {appState} from "app/state";
import {toast} from "app/toast";

describe('boolean filter defaults', () => {
    it('stores the displayed choice for a boolean field outside track flags', () => {
        document.body.innerHTML = '<div id="filter-builder-rows"></div>';
        appState.filterBuilderCatalog = [{group: 'general', label: 'General', fields: [
            {field: 'is_streamable', label: 'Is Streamable', value_type: 'bool_select', operators: ['eq', 'neq', 'is_null']},
        ]}];
        appState.fieldPopulation = {'general.is_streamable': true};
        const rule = fbNormalizeRule({source: 'general', field: 'is_streamable', operator: 'eq', values: []});
        appState.filterBuilderRules = [rule];
        appState.filterBuilderDirty = false;

        renderFilterBuilderRows();
        expect(document.querySelector('[data-role="bool-combo"] .combobox-input').value).toBe('Yes');
        expect(rule.values).toEqual(['1']);
        expect(appState.filterBuilderDirty).toBe(true);

        document.querySelector('[data-role="bool-combo"] .combobox-input').click();
        document.querySelector('[data-role="bool-combo"] .combobox-option[data-value="0"]').click();
        expect(JSON.parse(JSON.stringify(rule)).values).toEqual(['0']);
    });
});

describe("unavailable filter sources", () => {
    it("marks the rule row and shows the source warning", () => {
        document.body.innerHTML = `
            <div id="filter-builder-source-warning" hidden></div>
            <div id="filter-builder-rows"></div>
        `;
        appState.filterBuilderCatalog = [{
            group: "plex_title",
            label: "Plex Title",
            available: false,
            required_connection: "Plex",
            fields: [{field: "title", label: "Title", value_type: "free", operators: ["eq"]}],
        }];
        appState._fieldPopulationFetching = new Set();
        appState.fieldPopulation = {"plex_title.title": true};
        appState.filterLookupData = {};
        appState.filterBuilderRules = [fbNormalizeRule({
            id: "plex-rule",
            source: "plex_title",
            field: "title",
            operator: "eq",
            values: ["Alien"],
        })];

        renderFilterBuilderRows();

        expect(document.querySelector(".condition-row").classList.contains("is-source-unavailable")).toBe(true);
        const warning = document.getElementById("filter-builder-source-warning");
        expect(warning.hidden).toBe(false);
        expect(warning.textContent).toBe("This preset uses fields from Plex, so the filter rules that use those fields match nothing until a Plex connection is added in Settings\u00A0→\u00A0Connections.");
    });

    it("keeps an available rule free of warning styling across renders", () => {
        document.body.innerHTML = '<div id="filter-builder-rows"></div>';
        appState.filterBuilderCatalog = [{
            group: "video", label: "Video", available: true,
            fields: [{field: "format", label: "Format", value_type: "free", operators: ["eq"]}],
        }];
        appState.filterBuilderRules = [fbNormalizeRule({
            source: "video", field: "format", operator: "eq", values: ["HEVC"],
        })];

        renderFilterBuilderRows();
        expect(document.querySelector(".condition-row").classList.contains("is-source-unavailable")).toBe(false);
        renderFilterBuilderRows();
        expect(document.querySelector(".condition-row").classList.contains("is-source-unavailable")).toBe(false);
    });

    it("does not paint availability warnings into the read-only template preview", () => {
        document.body.innerHTML = '<div id="filter-builder-templates-rows"></div>';
        appState.filterBuilderCatalog = [{
            group: "plex_title",
            label: "Plex Title",
            available: false,
            fields: [{field: "title", label: "Title", value_type: "free", operators: ["eq"]}],
        }];
        appState.filterBuilderRules = [fbNormalizeRule({
            source: "plex_title", field: "title", operator: "eq", values: ["Alien"],
        })];

        renderFilterBuilderRows("filter-builder-templates-rows");

        expect(document.querySelector(".condition-row").classList.contains("is-source-unavailable")).toBe(false);
    });
});
// saveFilterPreset() auto-select regression
//
// Regression guard: renderFilterPresetSelect() (presets.js) reads the
// #preset-id hidden input BEFORE falling back to
// appState.currentFilterPresetId. saveFilterPreset() must write that
// hidden input BEFORE calling renderFilterPresetSelect(), or the
// dropdown reverts to whatever preset was selected before the save.

describe('saveFilterPreset() auto-selects the saved preset', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <input id="filter-builder-name" value="My Filter" />
            <input id="filter-builder-preset-id" value="" />
            <input id="preset-id" value="__none__" />
            <input id="filter-preset-id" value="__none__" />
        `;
        appState.filterBuilderRules = [];
        appState.currentFilterPresetId = '__none__';
        appState.filterPresets = [{ id: '49', name: 'My Filter' }];

        global.fetch = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            headers: { get: () => 'application/json' },
            json: () => Promise.resolve({
                ok: true,
                data: {
                    saved_preset_id: '49',
                    presets: [{ id: '49', name: 'My Filter' }],
                },
            }),
        });
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('updates the #preset-id hidden input to the newly saved id', async () => {
        await saveFilterPreset();

        expect(document.getElementById('preset-id').value).toBe('49');
    });

    it('updates appState.currentFilterPresetId to the newly saved id', async () => {
        await saveFilterPreset();

        expect(appState.currentFilterPresetId).toBe('49');
    });

    // The select and the table must not disagree. #preset-id above is only what the
    // dropdown displays; #filter-preset-id is the input collectRequestParams() actually
    // sends, and only submitFilters() copies one into the other, which the builder's
    // save path bypasses by calling fetchTable() directly. Left unsynced, the user builds
    // a filter, saves it, sees its name in the toolbar, and gets the whole unfiltered
    // library back because the previous selection was "Show All".
    it('points the table refetch at the saved preset, not the one it replaced', async () => {
        await saveFilterPreset();

        expect(document.getElementById('filter-preset-id').value).toBe('49');
    });
});

describe('saveFilterPreset() comparison validation', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div id="filter-builder-modal">
                <div class="modal-content">
                    <input id="filter-builder-name" value="Compared fields" />
                    <input id="filter-builder-preset-id" value="" />
                    <div id="filter-builder-rows"></div>
                    <div class="modal-footer modal-footer--split">
                        <button id="filter-builder-save-btn"><i></i>Save preset</button>
                    </div>
                </div>
            </div>
        `;
        appState._fieldPopulationFetching = new Set();
        appState.fieldPopulation = {'file.file_size': true};
        appState.filterLookupData = {};
        appState.filterBuilderCatalog = [{
            group: 'file', label: 'File', fields: [{
                field: 'file_size', label: 'File size', operators: ['eq'],
                comparison: {domain: 'bytes', kind: 'number', percent: true},
            }],
        }];
        appState.filterBuilderRules = [fbNormalizeRule({
            source: 'file', field: 'file_size', operator: 'eq', values: [],
            compare_to: {source: '', field: ''},
        })];
        global.fetch = vi.fn();
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('reports an invalid comparison in a toast rather than inside the row', async () => {
        await saveFilterPreset();

        expect(document.querySelector('.condition-comparison-error')).toBeNull();
        expect(document.querySelector('.toast--error .toast__msg')?.textContent)
            .toBe('Select a compatible comparison field.');
        expect(global.fetch).not.toHaveBeenCalled();
    });
});

// The value field's suggestions for a name_map lookup

/** Renders the builder's rows and opens the first value field's menu with this text typed. */
async function openValueMenu(query) {
    renderFilterBuilderRows();
    const input = document.querySelector('#filter-builder-rows .token-field-text');
    input.focus();
    input.value = query;
    input.dispatchEvent(new Event('input', {bubbles: true}));
    // The field asks its library after a pause while typing, and the menu settles after it.
    await new Promise((resolve) => setTimeout(resolve, 250));
}

/** The distinct-values requests the builder made, which a lookup or calculated field never needs. */
const distinctValueRequests = () => global.fetch.mock.calls.map((call) => String(call[0])).filter((url) => url.includes('distinct-values'));

const suggestionValues = () => {
    const menu = document.querySelector('#filter-builder-rows .token-field-menu');
    return menu && !menu.hidden ? [...menu.querySelectorAll("[role='option']")].map((row) => row.dataset.value) : [];
};

describe('value suggestions for a name_map field', () => {
    beforeEach(() => {
        appState.filterBuilderCatalog = [{
            group: 'title',
            fields: [{ field: 'mediamanager_tags', value_type: 'name_map', lookup_type: 'mediamanager_tags', operators: ['eq'] }],
        }];
        appState.filterLookupData = {
            libraries: [],
            mediamanager_tags: [{ name: 'downloaded' }, { name: 'HDR' }],
            mediamanager_custom_formats: [],
        };
        appState._fieldPopulationFetching = new Set();
        appState.fieldPopulation = {'title.mediamanager_tags': true};
        document.body.innerHTML = '<div id="filter-builder-rows"></div>';
        appState.filterBuilderRules = [
            fbNormalizeRule({ id: 'r1', source: 'title', field: 'mediamanager_tags', operator: 'eq', values: [] }),
        ];
        global.fetch = vi.fn(async () => ({status: 200, ok: true, json: async () => ({ok: true, data: {}})}));
    });

    afterEach(() => {
        document.body.innerHTML = '';
        vi.restoreAllMocks();
    });

    it('offers name-valued tokens (not numeric ids) from the mediamanager_tags pool', async () => {
        await openValueMenu('');

        const values = suggestionValues();
        expect(values).toContain('downloaded');
        expect(values).toContain('HDR');
        // The token value is the NAME. Never a numeric id.
        expect(values.every((v) => Number.isNaN(Number(v)))).toBe(true);
        expect(distinctValueRequests()).toEqual([]);
    });

    it('filters the pool by the typed query', async () => {
        await openValueMenu('hd');

        expect(suggestionValues()).toEqual(['HDR']);
    });

    it('excludes names already selected on the rule', async () => {
        appState.filterBuilderRules = [
            fbNormalizeRule({ id: 'r1', source: 'title', field: 'mediamanager_tags', operator: 'eq', values: ['downloaded'] }),
        ];
        await openValueMenu('');

        expect(suggestionValues()).toEqual(['HDR']);
    });
});

// The value field's suggestions on a calculated field
//
// A calculated field is an expression, not a column: the distinct-values endpoint has
// nothing to SELECT DISTINCT over and rejects it with a 400, and answering it properly
// would mean evaluating the expression across the whole library. The full scan the
// catalog's derived rollups exist to avoid. Every focus and keystroke in the value box
// fired one of those doomed requests before this guard.

describe('value suggestions for a calculated field', () => {
    beforeEach(() => {
        appState.filterBuilderCatalog = [{
            group: 'calc_audio',
            calculated: true,
            fields: [
                { field: 'language_count', type: 'integer', value_type: 'free', operators: ['gt'] },
                { field: 'total_stream_size', type: 'bytes', value_type: 'free', operators: ['gt'] },
            ],
        }];
        document.body.innerHTML = '<div id="filter-builder-rows"></div>';
        global.fetch = vi.fn(async () => ({status: 200, ok: true, json: async () => ({ok: true, data: {}})}));
    });

    afterEach(() => {
        document.body.innerHTML = '';
        vi.restoreAllMocks();
    });

    it('never asks the distinct-values endpoint for one', async () => {
        appState.filterBuilderRules = [
            fbNormalizeRule({ id: 'r1', source: 'calc_audio', field: 'language_count', operator: 'gt', values: [] }),
        ];
        await openValueMenu('');

        expect(distinctValueRequests()).toEqual([]);
    });

    it("offers the field type's hint templates instead, under their heading", async () => {
        appState.filterBuilderRules = [
            fbNormalizeRule({ id: 'r1', source: 'calc_audio', field: 'total_stream_size', operator: 'gt', values: [] }),
        ];
        await openValueMenu('');

        expect(suggestionValues()).toContain('1GB');
        expect(document.querySelector('#filter-builder-rows .token-field-menu .menu-heading')?.textContent).toBe('Templates');
    });

    it('filters those hints by the typed query', async () => {
        appState.filterBuilderRules = [
            fbNormalizeRule({ id: 'r1', source: 'calc_audio', field: 'total_stream_size', operator: 'gt', values: [] }),
        ];
        await openValueMenu('mb');

        expect(suggestionValues()).toEqual(['100MB', '700MB']);
    });
});

// preset combo enable/disable across builder modes
//
// Regression guard: "New preset" disables the preset combo so an in-progress
// draft can't be silently discarded by switching presets. The modal is only
// hidden, never destroyed, so nothing re-creates the combo on reopen. Loading
// a saved preset has to re-enable it. Otherwise Save (which ends by closing
// the modal) strands the combo disabled for the rest of the page's life, and
// every later open shows a preset you cannot switch away from.

describe('filter builder preset combo mode', () => {
    const trigger = () => document.querySelector('#filter-builder-preset-combo .combobox-toggle');

    beforeEach(() => {
        document.body.innerHTML = `
            <div id="filter-builder-modal" hidden>
                <button class="btn btn--danger" id="filter-builder-delete-btn"></button>
                <input id="filter-builder-name" value="" />
                <input id="filter-builder-preset-id" value="" />
                <div id="filter-builder-preset-combo"></div>
                <div id="filter-builder-rows"></div>
            </div>
        `;
        createComboBox({
            container: document.getElementById('filter-builder-preset-combo'),
            options: [{ value: '6', label: 'ASS Subs' }],
            selectedValue: '6',
            registryId: 'filter-builder-preset-combo',
        });
        appState.filterPresets = [{ id: '6', name: 'ASS Subs', rules: [] }];
        appState.filterBuilderRules = [];
    });

    it('disables the combo while composing a new preset', () => {
        fbLoadPresetIntoBuilder('6');
        expect(trigger().disabled).toBe(false);

        startNewFilterPreset();

        expect(trigger().disabled).toBe(true);
    });

    it('re-enables the combo when a saved preset is loaded again after a save', () => {
        startNewFilterPreset();
        expect(trigger().disabled).toBe(true);

        // Reopening the builder resolves to a saved preset and loads it.
        fbLoadPresetIntoBuilder('6');

        expect(trigger().disabled).toBe(false);
    });

    it('clears the dirty state after replacing the buffer with a saved preset', () => {
        appState.filterBuilderDirty = true;

        fbLoadPresetIntoBuilder('6');

        expect(appState.filterBuilderDirty).toBe(false);
    });

    it('leaves the combo usable for a draft seeded from the temporary filter', async () => {
        // A seeded draft is create mode too, but switching presets is supported there
        // (it costs nothing to abandon. The temp filter still lives in the chip/URL).
        startNewFilterPreset();

        await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([
            { source: 'video', field: 'codec_id', operator: 'contains', values: ['hevc'] },
        ]));

        expect(trigger().disabled).toBe(false);
    });
});

// renderFilterBuilderRows() value field cleanup

describe('renderFilterBuilderRows() value field cleanup', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="filter-builder-rows"></div>';
        appState.filterBuilderCatalog = [{group: 'file', fields: [{field: 'x', value_type: 'free', operators: ['contains']}]}];
        appState._fieldPopulationFetching = new Set();
        appState.fieldPopulation = {'file.x': true};
        global.fetch = vi.fn(async () => ({ok: true, status: 200, json: async () => ({ok: true, data: {values: ['abc'], over_limit: false}})}));
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('unbinds an open value menu\'s window "resize" listener before re-rendering', async () => {
        // Regression: an open menu tracks its field on window "resize". Re-rendering used
        // to drop the field without removing that listener, leaking one per render.
        appState.filterBuilderRules = [
            fbNormalizeRule({ source: 'file', field: 'x', operator: 'contains', values: [] }),
        ];
        await openValueMenu('');
        expect(suggestionValues()).toEqual(['abc']);

        const removeSpy = vi.spyOn(window, 'removeEventListener');
        renderFilterBuilderRows();

        expect(removeSpy).toHaveBeenCalledWith('resize', expect.any(Function));
    });
});


describe('filter preset save failures', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it.each([
        ['string', 'The preset could not be saved.'],
        ['structured', {code: 'save_failed', message: 'The preset could not be saved.', meta: {}}],
    ])('shows the server message in a toast for a %s error without an alert', async (_shape, error) => {
        document.body.innerHTML = `
            <div id="filter-builder-modal">
                <input id="filter-builder-name" value="My preset">
                <input id="filter-builder-preset-id" value="7">
                <div id="filter-builder-rows"></div>
            </div>
        `;
        appState.filterBuilderDirty = true;
        appState.filterBuilderRules = [];
        const request = vi.fn().mockResolvedValue({
            ok: false, status: 400, headers: {get: () => 'application/json'},
            json: async () => ({ok: false, error}),
        });
        vi.stubGlobal('fetch', request);
        const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});
        const toastSpy = vi.spyOn(toast, 'error');

        await saveFilterPreset();

        expect(request).toHaveBeenCalledWith('/ui/media/filter-presets/save', expect.any(Object));
        expect(toastSpy).toHaveBeenCalledWith('The preset could not be saved.');
        expect(document.body.textContent).toContain('The preset could not be saved.');
        expect(document.getElementById('filter-builder-modal').hidden).toBe(false);
        expect(appState.filterBuilderDirty).toBe(true);
        expect(alertSpy).not.toHaveBeenCalled();
    });
});

describe('duplicateSelectedFilterPreset() builder identity', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
        appState.currentFilterPresetId = '';
    });

    it.each(['', '81'])('uses only the builder id "%s" while the table uses 12', async (builderId) => {
        document.body.innerHTML = '<input id="filter-builder-preset-id">';
        document.getElementById('filter-builder-preset-id').value = builderId;
        appState.currentFilterPresetId = '12';
        const request = vi.fn().mockResolvedValue({
            ok: false, status: 400, headers: {get: () => 'application/json'},
            text: async () => JSON.stringify({ok: false, error: 'Duplicate refused.'}),
        });
        vi.stubGlobal('fetch', request);
        const warning = vi.spyOn(toast, 'warning');
        vi.spyOn(toast, 'error');

        await duplicateSelectedFilterPreset();

        if (builderId === '') {
            expect(request).not.toHaveBeenCalled();
            expect(warning).toHaveBeenCalledWith('Save the current preset before duplicating.');
            return;
        }
        expect(request).toHaveBeenCalledTimes(1);
        const [url, init] = request.mock.calls[0];
        expect(url).toBe('/ui/media/filter-presets/duplicate');
        expect(new URLSearchParams(init.body).get('preset_id')).toBe('81');
    });
});

describe('a typed library', () => {
    beforeEach(() => {
        appState.filterBuilderCatalog = [{group: 'file', label: 'File', fields: [{field: 'library_id', label: 'Library', value_type: 'id_map', lookup_type: 'libraries', operators: ['eq']}]}];
        appState.filterLookupData = {libraries: [{id: 1, name: 'Movies'}, {id: 2, name: '1984'}]};
        appState._fieldPopulationFetching = new Set();
        appState.fieldPopulation = {'file.library_id': true};
        appState.filterBuilderRules = [fbNormalizeRule({id: 'r1', source: 'file', field: 'library_id', operator: 'eq', values: []})];
        document.body.innerHTML = '<input id="filter-builder-name" value="One"><input id="filter-builder-preset-id" value=""><div id="filter-builder-rows"></div>';
        global.fetch = vi.fn(async () => ({status: 200, ok: true, headers: {get: () => 'application/json'}, json: async () => ({ok: false, error: 'Not now.'})}));
        vi.spyOn(toast, 'warning').mockImplementation(() => {});
        vi.spyOn(toast, 'error').mockImplementation(() => {});
        renderFilterBuilderRows();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        vi.restoreAllMocks();
    });

    const saves = () => global.fetch.mock.calls.filter((call) => String(call[0]).includes('/filter-presets/save'));

    it('that is no library keeps the filter unsaved, since the filter without it finds other files', async () => {
        document.querySelector('#filter-builder-rows .token-field-text').value = '1';
        await saveFilterPreset();

        expect(saves()).toHaveLength(0);
        expect(toast.warning).toHaveBeenCalledTimes(1);
    });

    it('that is no library keeps the temporary filter as it was', async () => {
        // A finished rule beside it, so an Apply that went ahead would leave a filter of that rule alone.
        appState.filterBuilderRules.push(fbNormalizeRule({id: 'r2', source: 'file', field: 'library_id', operator: 'eq', values: ['2']}));
        appState.filterBuilderDirty = true;
        renderFilterBuilderRows();
        document.querySelector('#filter-builder-rows .token-field-text').value = '1';
        await applyFilterBuilderAsTempFilter();

        expect(toast.warning).toHaveBeenCalledTimes(1);
        expect(document.querySelector('#filter-builder-rows .token-field-text').value).toBe('1');
        expect(appState.filterBuilderDirty).toBe(true);
    });

    it('is saved as the library of that name', async () => {
        document.querySelector('#filter-builder-rows .token-field-text').value = '1984';
        await saveFilterPreset();

        expect(saves()).toHaveLength(1);
        expect(appState.filterBuilderRules[0].values).toEqual(['2']);
    });
});
