import {openBuilderFromFixture} from "./builder-catalog-fixture";
/**
 * "Graduating" a temporary filter into a saved preset.
 *
 * Opening the builder from the temp-filter chip seeds a CREATE-mode draft. Saving it means
 * the ad-hoc filter has become a real preset, so the temporary filter must be cleared.
 * Otherwise the identical rules would be applied twice (preset AND temp) and the chip would
 * linger with nothing left to represent. Saving any *other* draft must leave it alone.
 *
 * Mirrors: web/assets/js/app/filter-builder.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/temp-filter', () => ({
    setTempFilterRules: vi.fn(),
    getTempFilterRules: vi.fn(() => []),
}));

vi.mock('app/presets', () => ({
    fetchTable: vi.fn(),
    renderFilterPresetSelect: vi.fn(),
    renderColumnPresetSelect: vi.fn(),
    renderStylePresetSelect: vi.fn(),
    syncFilterPresetsBootstrap: vi.fn(),
    getCombobox: vi.fn(() => null),
}));

// The builder's preset dropdown is a combobox, not a <select>. Stub the registry so the
// create-mode reset has something real to drive. The bug this replaced was the code
// resetting a #filter-builder-preset-select that exists nowhere in the DOM, silently doing
// nothing while the combobox went on displaying an unrelated preset.
const fakeCombo = {
    setValue: vi.fn(),
    getValue: vi.fn(() => "matches"),
    setOptions: vi.fn(),
    setDisabled: vi.fn(),
    destroy: vi.fn(),
    subscribe: vi.fn(() => vi.fn()),
};

vi.mock('app/combobox', () => ({
    getCombobox: vi.fn(() => fakeCombo),
    // renderFilterBuilderRows() keeps every combobox it creates and destroys them on the next
    // render, so this must return something honoring that contract.
    createComboBox: vi.fn(() => fakeCombo),
    getComboboxFromElement: vi.fn(() => fakeCombo),
}));

import {
    applyFilterBuilderAsTempFilter,
    openFilterBuilder,
    openFilterBuilderWithRules,
    saveFilterPreset,
    startNewFilterPreset,
} from 'app/filter-builder';
import {setTempFilterRules} from 'app/temp-filter';
import {appState} from 'app/state';

const AV1_RULE = {source: 'video', field: 'format', operator: 'eq', values: ['AV1']};

describe('temp-filter graduation', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div id="filter-builder-modal" hidden>
                <div id="filter-builder-rows"></div>
            </div>
            <input id="filter-builder-name" value="My Filter" />
            <input id="filter-builder-preset-id" value="" />
            <input id="preset-id" value="__none__" />
            <input id="filter-preset-id" value="__none__" />
            <button id="filter-builder-apply-btn" hidden></button>
        `;
        appState.filterBuilderRules = [];
        appState.filterBuilderCatalog = [];
        appState.filterPresets = [{id: '49', name: 'My Filter'}];
        appState.currentFilterPresetId = '__none__';

        global.fetch = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            headers: {get: () => 'application/json'},
            json: () => Promise.resolve({
                ok: true,
                data: {saved_preset_id: '49', presets: [{id: '49', name: 'My Filter'}]},
            }),
        });
        vi.clearAllMocks();
    });

    afterEach(() => {
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });

    describe('openFilterBuilderWithRules()', () => {
        it('seeds the builder with the temporary filter rules', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));

            expect(appState.filterBuilderRules).toHaveLength(1);
            expect(appState.filterBuilderRules[0]).toMatchObject({
                source: 'video', field: 'format', operator: 'eq', values: ['AV1'],
            });
        });

        it('opens in CREATE mode so a save cannot overwrite an existing preset', async () => {
            document.getElementById('filter-builder-preset-id').value = '7';
            document.getElementById('filter-builder-name').value = 'Existing';

            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));

            expect(document.getElementById('filter-builder-preset-id').value).toBe('');
            expect(document.getElementById('filter-builder-name').value).toBe('');
        });

        it('reveals the modal', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));

            expect(document.getElementById('filter-builder-modal').hidden).toBe(false);
        });

        it('falls back to one empty rule when given nothing', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([]));

            expect(appState.filterBuilderRules).toHaveLength(1);
        });

        it('blanks the preset combobox so it cannot name a preset over a blank draft', async () => {
            // setOptions() falls back to the first option when the current value matches none,
            // so without an explicit blank the dropdown labels the draft with a real preset.
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));

            expect(fakeCombo.setValue).toHaveBeenCalledWith('', true);
        });

        it('reveals Apply — a temporary filter can be re-applied without being saved', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));

            expect(document.getElementById('filter-builder-apply-btn').hidden).toBe(false);
        });
    });

    describe('Apply button visibility', () => {
        it('stays hidden for a normal preset open — there is nothing to apply', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilder(''));

            expect(document.getElementById('filter-builder-apply-btn').hidden).toBe(true);
        });

        it('hides again when "New preset" replaces the seeded draft', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            startNewFilterPreset();

            expect(document.getElementById('filter-builder-apply-btn').hidden).toBe(true);
        });
    });

    describe('applyFilterBuilderAsTempFilter()', () => {
        it('re-applies the edited rules as a temporary filter, persisting nothing', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            appState.filterBuilderRules = [{source: 'video', field: 'format', operator: 'eq', values: ['VP9']}];

            await applyFilterBuilderAsTempFilter();

            expect(setTempFilterRules).toHaveBeenCalledWith([
                {source: 'video', field: 'format', operator: 'eq', values: ['VP9']},
            ]);
            // No save request: Apply is the ad-hoc counterpart to Save preset, not a save.
            expect(global.fetch).not.toHaveBeenCalled();
        });

        it('requires no name, unlike Save — there is nothing to name', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            document.getElementById('filter-builder-name').value = '';

            await applyFilterBuilderAsTempFilter();

            expect(setTempFilterRules).toHaveBeenCalled();
        });

        it('drops a half-built rule instead of putting junk in the shareable URL', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            appState.filterBuilderRules = [AV1_RULE, {source: '', field: '', operator: 'eq', values: []}];

            await applyFilterBuilderAsTempFilter();

            expect(setTempFilterRules).toHaveBeenCalledWith([AV1_RULE]);
        });

        it('leaves out a rule with no value, and keeps the OR it ended its group with', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            const unfinished = {source: 'file', field: 'file_size', operator: 'gt', values: [], connector: 'or'};
            const isEmpty = {source: 'file', field: 'file_size', operator: 'is_null', values: []};
            const comparison = {source: 'file', field: 'file_size', operator: 'gt', values: [], compare_to: {source: 'general', field: 'file_size'}};
            appState.filterBuilderCatalog = [
                {group: 'file', label: 'File', fields: [{field: 'file_size', label: 'File Size', operators: ['gt'], comparison: {domain: 'bytes', kind: 'number'}}]},
                {group: 'general', label: 'General', fields: [{field: 'file_size', label: 'File Size', operators: ['gt'], comparison: {domain: 'bytes', kind: 'number'}}]},
            ];
            appState.filterBuilderRules = [unfinished, AV1_RULE, unfinished, isEmpty, comparison];

            await applyFilterBuilderAsTempFilter();

            expect(setTempFilterRules).toHaveBeenCalledWith([{...AV1_RULE, connector: 'or'}, isEmpty, comparison]);
        });

        it('clears the temporary filter when every rule was deleted', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            appState.filterBuilderRules = [{source: '', field: '', operator: 'eq', values: []}];

            await applyFilterBuilderAsTempFilter();

            expect(setTempFilterRules).toHaveBeenCalledWith([]);
        });

        it('closes the builder without a discard prompt — the edits were applied, not lost', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            appState.filterBuilderDirty = true;

            await applyFilterBuilderAsTempFilter();

            expect(document.getElementById('filter-builder-modal').hidden).toBe(true);
        });

        it('leaves the temp filter alone on a later Save — Apply already consumed the draft', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            await applyFilterBuilderAsTempFilter();
            vi.clearAllMocks();

            await saveFilterPreset();

            expect(setTempFilterRules).not.toHaveBeenCalledWith([], {silent: true});
        });
    });

    describe('saveFilterPreset()', () => {
        it('stays open on the graduated preset, which offers no Apply', async () => {
            // The builder stays open after a save. The draft is now preset 49, so a later
            // save updates it, and Apply, which exists for a temporary filter alone, hides.
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            document.getElementById('filter-builder-name').value = 'AV1 files';

            await saveFilterPreset();

            expect(document.getElementById('filter-builder-modal').hidden).toBe(false);
            expect(document.getElementById('filter-builder-preset-id').value).toBe('49');
            expect(document.getElementById('filter-builder-apply-btn').hidden).toBe(true);
        });

        it('clears the temporary filter when the draft was seeded from it', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            document.getElementById('filter-builder-name').value = 'AV1 files';

            await saveFilterPreset();

            expect(setTempFilterRules).toHaveBeenCalledWith([], {silent: true});
        });

        it('activates the graduated preset for the refetch', async () => {
            // Continuity: the temp filter was showing these rows, and the graduated preset
            // now carries the same rules. The fetch after saving must use it. fetchTable()
            // reads #filter-preset-id directly (it does not go through submitFilters), so
            // the mirror has to be set here or the table reverts to the previous preset.
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            document.getElementById('filter-builder-name').value = 'AV1 files';

            await saveFilterPreset();

            expect(document.getElementById('filter-preset-id').value).toBe('49');
        });

        it('does not touch the temporary filter when editing a normal preset', async () => {
            // The two are independent: a temp filter narrowing the view has nothing to do
            // with the user editing some other preset.
            await openBuilderFromFixture("filter", () => openFilterBuilder(''));
            document.getElementById('filter-builder-name').value = 'Something else';
            document.getElementById('filter-preset-id').value = '7';

            await saveFilterPreset();

            expect(setTempFilterRules).not.toHaveBeenCalled();
            // The refetch follows the save whether or not a temp filter was involved. Every
            // save already switches the toolbar select to the preset it just wrote, so
            // leaving the request pinned to preset 7 would only make the table contradict
            // the name beside it. See the mirror tests in filter-builder.test.js.
            expect(document.getElementById('filter-preset-id').value).toBe('49');
        });

        it('does not clear the temp filter when "New preset" replaced the seeded draft', async () => {
            // "New preset" throws the seeded rules away for a blank draft, exactly as loading
            // a preset does. The preset saved afterwards has nothing to do with the temporary
            // filter, so clearing it would silently drop a filter the user never touched.
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            startNewFilterPreset();
            document.getElementById('filter-builder-name').value = 'Unrelated preset';

            await saveFilterPreset();

            expect(setTempFilterRules).not.toHaveBeenCalled();
        });

        it('graduates only once — a second save is a normal save', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([AV1_RULE]));
            document.getElementById('filter-builder-name').value = 'AV1 files';
            await saveFilterPreset();
            vi.clearAllMocks();

            await saveFilterPreset();

            expect(setTempFilterRules).not.toHaveBeenCalled();
        });
    });
});
