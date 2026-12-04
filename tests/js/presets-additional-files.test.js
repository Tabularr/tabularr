/**
 * Choosing a filter preset opens the table in the preset's default Also Show mode, and a
 * builder save follows the saved preset's default when it chooses another preset or changes
 * the default of the one shown.
 *
 * Mirrors: web/assets/js/app/presets.js, web/assets/js/app/filter-builder.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const calls = [];
vi.mock("app/filters", () => ({
    applyFilterPresetAdditionalFiles: vi.fn((id) => calls.push(["context", id])),
    clearAllFilters: vi.fn(),
    onFilterPresetChange: vi.fn(() => calls.push(["fetch"])),
}));
vi.mock("app/detail-panel", () => ({
    clearDetailSelectionForTableReload: vi.fn(),
    onColumnPresetChange: vi.fn(),
    postForm: vi.fn(),
}));

import {selectFilterPreset} from "app/presets";
import {fbLoadPresetIntoBuilder, saveFilterPreset} from "app/filter-builder";
import {postForm} from "app/detail-panel";
import {initComboboxAuto, getCombobox} from "app/combobox";
import {appState} from "app/state";

describe("selectFilterPreset()", () => {
    afterEach(() => {
        calls.length = 0;
        document.body.innerHTML = "";
    });

    it("applies the preset's default Also Show mode before the table reloads", () => {
        document.body.innerHTML = '<input id="preset-id" value="__none__">';

        selectFilterPreset("12");

        expect(calls).toEqual([["context", "12"], ["fetch"]]);
    });
});

describe("saving a filter preset", () => {
    const MENU = JSON.stringify({options: [
        {value: "matches", label: "Matching files"},
        {value: "folder", label: "Whole folder"},
        {value: "title", label: "Whole title"},
    ], value: "matches"});

    beforeEach(() => {
        document.body.innerHTML = `
            <div id="filter-builder-modal"><div id="filter-builder-rows"></div></div>
            <input id="filter-builder-name" value="SD">
            <input id="filter-builder-preset-id" value="">
            <div id="filter-builder-additional-files-combo" data-combo='${MENU}'></div>
            <input id="preset-id" value="12">
            <input id="filter-preset-id" value="12">
        `;
        initComboboxAuto();
        appState.filterBuilderRules = [];
        appState.filterPresets = [{id: "12", name: "SD", rules: [], additional_files: "title"}];
        appState.currentFilterPresetId = "12";
    });

    afterEach(() => {
        calls.length = 0;
        vi.clearAllMocks();
        document.body.innerHTML = "";
    });

    /** @param {string} savedId @param {string} savedContext */
    function saves(savedId, savedContext) {
        vi.mocked(postForm).mockResolvedValue({ok: true, data: {
            saved_preset_id: savedId,
            presets: [{id: "12", name: "SD", rules: [], additional_files: savedId === "12" ? savedContext : "title"},
                {id: "40", name: "New", rules: [], additional_files: savedContext}],
        }});
    }

    it("loads the preset's default into the form and sends it", async () => {
        fbLoadPresetIntoBuilder("12");
        expect(getCombobox("filter-builder-additional-files-combo").getValue()).toBe("title");
        saves("12", "title");

        await saveFilterPreset();

        expect(vi.mocked(postForm).mock.calls[0][1]).toMatchObject({additional_files: "title", preset_id: "12"});
        expect(calls).toEqual([]);
    });

    it("follows the default when the save changes it on the preset shown", async () => {
        fbLoadPresetIntoBuilder("12");
        getCombobox("filter-builder-additional-files-combo").setValue("matches");
        saves("12", "");

        await saveFilterPreset();

        expect(vi.mocked(postForm).mock.calls[0][1]).toMatchObject({additional_files: ""});
        expect(calls).toEqual([["context", "12"]]);
    });

    it("follows the default of a new preset the save chooses", async () => {
        getCombobox("filter-builder-additional-files-combo").setValue("folder");
        saves("40", "folder");

        await saveFilterPreset();

        expect(vi.mocked(postForm).mock.calls[0][1]).toMatchObject({additional_files: "folder", preset_id: ""});
        expect(calls).toEqual([["context", "40"]]);
    });
});
