import {openBuilderFromFixture} from "./builder-catalog-fixture";
/**
 * The filter builder's preset dropdown must name the preset actually loaded.
 *
 * It is a custom combobox, but the builder used to drive a <select id="filter-builder-preset-select">
 * that exists nowhere in the DOM. A leftover from before the combobox migration. Every write to
 * it was a silent no-op on null, and combobox.setOptions() falls back to the FIRST option when the
 * current value matches none. So the dropdown named whatever preset sorted first while the builder
 * edited a different one (or a blank draft). The <select> is gone; these pin the combobox calls.
 *
 * The name field and #filter-builder-preset-id were always correct, and Save/Delete/Duplicate read
 * the hidden input. This was a display lie, never data loss. That is exactly why it survived:
 * nothing downstream was broken enough to fail.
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

const fakeCombo = {
    setValue: vi.fn(),
    setOptions: vi.fn(),
    setDisabled: vi.fn(),
    destroy: vi.fn(),
    subscribe: vi.fn(() => vi.fn()),
};

vi.mock('app/combobox', () => ({
    getCombobox: vi.fn(() => fakeCombo),
    createComboBox: vi.fn(() => fakeCombo),
    getComboboxFromElement: vi.fn(() => fakeCombo),
}));

import {openFilterBuilder, openFilterBuilderWithRules, startNewFilterPreset} from 'app/filter-builder';
import {appState} from 'app/state';

describe('filter builder preset combobox', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div id="filter-builder-modal" hidden><div id="filter-builder-rows"></div></div>
            <div id="filter-builder-preset-combo"></div>
            <input id="filter-builder-name" value="" />
            <input id="filter-builder-preset-id" value="" />
            <input id="preset-id" value="__none__" />
            <input id="filter-preset-id" value="__none__" />
            <button id="filter-builder-apply-btn" hidden></button>
        `;
        // "ASS Subs" sorts first. The value the broken code fell back to.
        appState.filterPresets = [
            {id: '6', name: 'ASS Subs', rules: []},
            {id: '7', name: 'RSG', rules: []},
            {id: '50', name: 'Plex', rules: []},
        ];
        appState.filterBuilderRules = [];
        appState.filterBuilderCatalog = [];
        appState.currentFilterPresetId = '__none__';
        vi.clearAllMocks();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    describe('loading a preset', () => {
        it('shows the loaded preset, not whichever sorts first', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilder('7'));

            expect(fakeCombo.setValue).toHaveBeenCalledWith('7', true);
        });

        it('loads it silently, so the subscriber cannot re-load over the draft', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilder('7'));

            // Second arg true == silent. A programmatic load is not the user picking.
            expect(fakeCombo.setValue.mock.calls.every((c) => c[1] === true)).toBe(true);
        });

        it('tracks a different preset rather than sticking on the first one opened', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilder('7'));
            vi.clearAllMocks();

            await openBuilderFromFixture("filter", () => openFilterBuilder('50'));

            expect(fakeCombo.setValue).toHaveBeenCalledWith('50', true);
        });

        it('keeps the name field in step with what the dropdown claims', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilder('7'));

            expect(document.getElementById('filter-builder-name').value).toBe('RSG');
            expect(fakeCombo.setValue).toHaveBeenCalledWith('7', true);
        });
    });

    describe('a draft with no preset identity', () => {
        it('blanks the dropdown for "New preset"', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilder('7'));
            vi.clearAllMocks();

            startNewFilterPreset();

            expect(fakeCombo.setValue).toHaveBeenCalledWith('', true);
        });

        it('blanks the dropdown for a temporary filter opened via the chip pencil', async () => {
            await openBuilderFromFixture("filter", () => openFilterBuilderWithRules([{source: 'video', field: 'format', operator: 'eq', values: ['VP9']}]));

            expect(fakeCombo.setValue).toHaveBeenCalledWith('', true);
        });

    });

    it('still names the fallback preset when asked for an id that no longer exists', async () => {
        // resolveEditableFilterPresetId() deliberately falls back to the first available
        // preset rather than opening empty, so the dropdown SHOULD name it. The invariant
        // that matters is that it agrees with the name field, whatever gets resolved.
        await openBuilderFromFixture("filter", () => openFilterBuilder('does-not-exist'));

        expect(document.getElementById('filter-builder-name').value).toBe('ASS Subs');
        expect(fakeCombo.setValue).toHaveBeenCalledWith('6', true);
    });
});
