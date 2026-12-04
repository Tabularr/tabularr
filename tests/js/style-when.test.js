import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {closeColumnPicker} from "app/column-picker";
import {getComboboxFromElement} from "app/combobox";
import {renderStyleBuilderRows, sbNormalizeStyle, saveStylePreset, startNewStylePreset, styleBuilderHasUnsavedEdit} from "app/style-builder";
import {filledWhen, normalizeWhen} from "app/style-when";
import {appState} from "app/state";
import {vi} from "vitest";

/** Mirrors: web/assets/js/app/style-when.js, and the rows of app/style-builder it lives in */

const field = (name, label, extra = {}) => ({field: name, label, operators: ["eq", "is_not_null"], ...extra});
const row = (id) => document.querySelector(`.style-builder-row[data-rule-id="${id}"]`);
const whenButton = (id) => row(id).querySelector('[data-action="toggle-when"]');
const settle = () => new Promise((resolve) => setTimeout(resolve));

/** Picks the column of a style's first condition. @param {string} id @param {string} key */
async function chooseColumn(id, key) {
    row(id).querySelector('.condition-row [data-action="open-column"]').click();
    document.querySelector(`[data-columns-source="${key.split(".")[0]}"]`).click();
    document.querySelector(`[data-columns-field="${key}"]`).click();
    await settle();
}

/** Picks an option of a combobox. @param {Element} host @param {string} value */
async function choose(host, value) {
    host.querySelector(".combobox-input").click();
    host.querySelector(`.combobox-option[data-value="${value}"]`).click();
    await settle();
}

beforeEach(() => {
    document.body.innerHTML = '<input id="style-builder-name" value="P"><input id="style-builder-preset-id" value="1"><div id="style-builder-rows"></div>';
    appState.styleBuilderCatalog = [
        {group: "audio", label: "Audio", multi_track: true, fields: [field("language", "Language"), field("default", "Default", {value_type: "bool_select"})]},
        {group: "text", label: "Text", multi_track: true, fields: [field("forced", "Forced", {value_type: "bool_select"})]},
        {group: "task_result", label: "This Run", fields: [field("match", "Match")]},
    ];
    appState.filterLookupData = {};
    appState.fieldPopulation = {};
    appState._fieldPopulationFetching = new Set(["audio", "text", "task_result"]);
    appState.activeStylePresetIds = [];
    appState.stylePresets = [];
    startNewStylePreset();
    appState.styleBuilderDirty = false;
    appState.styleBuilderRules = ["one", "two"].map((id) => sbNormalizeStyle({id, columns: [{source: "audio", field: "language"}], operator: "is_not_null"}));
    renderStyleBuilderRows();
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = "";
});

describe("Only When", () => {
    it("says Always until a style has conditions", () => {
        expect(whenButton("one").textContent).toContain("Always");
        expect(row("one").querySelector(".style-when")).toBeNull();
        expect(row("one").querySelector(".condition-row")).toBeNull();
    });

    it("opens on one empty condition in its own row, and closes again", async () => {
        const other = row("two");
        whenButton("one").click();
        expect(row("one").querySelectorAll(".condition-row")).toHaveLength(1);
        expect(whenButton("one").getAttribute("aria-expanded")).toBe("true");
        expect(row("two")).toBe(other);
        expect(row("two").querySelector(".condition-row")).toBeNull();

        whenButton("one").click();
        expect(row("one").querySelector(".condition-row")).toBeNull();
        expect(whenButton("one").textContent).toContain("Always");
    });

    it("builds a condition and counts it", async () => {
        whenButton("one").click();
        await chooseColumn("one", "audio.default");
        expect(appState.styleBuilderRules[0].when).toMatchObject([{source: "audio", field: "default", operator: "eq", values: ["1"]}]);
        expect(whenButton("one").textContent).toContain("Only When");
        expect(whenButton("one").textContent).toContain("1");
        expect(styleBuilderHasUnsavedEdit()).toBe(true);
    });

    it("starts a condition on the cell's own source with Same, and another source with Any", async () => {
        whenButton("one").click();
        await chooseColumn("one", "audio.default");
        expect(appState.styleBuilderRules[0].when[0].track).toBe("same");
        const track = row("one").querySelector('.condition-row [data-role="track-combo"]');
        track.querySelector(".combobox-input").click();
        expect(getComboboxFromElement(track).getOptions().find((option) => option.value === "same").title).toContain("The cell's own track");

        await chooseColumn("one", "text.forced");
        expect(appState.styleBuilderRules[0].when[0]).not.toHaveProperty("track");
    });

    it("leaves a run's recorded values out of its sources", () => {
        whenButton("one").click();
        row("one").querySelector('.condition-row [data-action="open-column"]').click();
        expect([...document.querySelectorAll("[data-columns-source]")].map((source) => source.dataset.columnsSource)).toEqual(["audio", "text"]);
        closeColumnPicker();
    });

    it("keeps its buttons and its drag handle apart from the style's", () => {
        whenButton("one").click();
        row("one").querySelector('.condition-row [data-action="add-rule-after"]').click();
        expect(appState.styleBuilderRules).toHaveLength(2);
        expect(row("one").querySelectorAll(".condition-row")).toHaveLength(2);
        const box = row("one").querySelector('.condition-row [data-action="toggle-enabled"]');
        box.click();
        expect(appState.styleBuilderRules[0].enabled).toBe(true);
        expect(appState.styleBuilderRules[0].when[0].enabled).toBe(false);

        const handle = row("one").querySelector(".condition-row .shared-builder-drag-handle");
        handle.dispatchEvent(new Event("dragstart", {bubbles: true, cancelable: true}));
        expect(appState.styleBuilderDragIndex ?? null).toBeNull();
    });

    it("removes the conditions and closes the panel", async () => {
        appState.styleBuilderRules[0].when = normalizeWhen([{source: "audio", field: "default", operator: "eq", values: ["1"]}]);
        renderStyleBuilderRows();
        whenButton("one").click();
        row("one").querySelector('[data-action="clear-when"]').click();
        expect(appState.styleBuilderRules[0].when).toEqual([]);
        expect(row("one").querySelector(".style-when")).toBeNull();
        expect(whenButton("one").textContent).toContain("Always");
        expect(document.activeElement).toBe(whenButton("one"));
    });

    it("saves its complete conditions alone", async () => {
        const request = vi.fn().mockResolvedValue({ok: true, status: 200, headers: {get: () => "application/json"}, json: async () => ({ok: true, data: {}})});
        vi.stubGlobal("fetch", request);
        appState.styleBuilderRules[0].when = normalizeWhen([{source: "audio", field: "default", operator: "eq", values: ["1"], track: "same"}, {source: "", connector: "or"}, {source: "audio"}]);
        renderStyleBuilderRows();
        document.getElementById("style-builder-name").value = "P";
        await saveStylePreset();
        const call = request.mock.calls.find(([url]) => url === "/ui/media/style-presets/save");
        const config = JSON.parse(new URLSearchParams(call[1].body).get("config_json"));
        expect(config.version).toBe(2);
        expect(config.styles[0].when).toMatchObject([{source: "audio", field: "default", track: "same", connector: "or"}, {source: "audio", field: ""}]);
        expect(filledWhen(appState.styleBuilderRules[0])).toHaveLength(2);
    });
});

describe("editing one style row", () => {
    it("redraws that row alone and keeps the focus on the control", async () => {
        const other = row("two");
        const before = row("one");
        const operator = row("one").querySelector('[data-role="operator-combo"]');
        operator.querySelector(".combobox-input").focus();
        await choose(operator, "eq");
        expect(row("one")).not.toBe(before);
        expect(row("two")).toBe(other);
        expect(document.activeElement).toBe(row("one").querySelector('[data-role="operator-combo"] .combobox-input'));
    });

    it("adds, duplicates, and removes a row beside the others", () => {
        const first = row("one");
        row("one").querySelector('[data-action="duplicate-style"]').click();
        expect(appState.styleBuilderRules).toHaveLength(3);
        expect(row("one")).toBe(first);
        expect([...document.querySelectorAll(".style-builder-row .shared-builder-row-num")].map((number) => number.textContent)).toEqual(["1", "2", "3"]);
        row("one").querySelector('[data-action="remove-style"]').click();
        expect(row("one")).toBeNull();
        expect(appState.styleBuilderRules).toHaveLength(2);
    });

    it("starts a style moved to other columns over, and keeps a condition its columns share", () => {
        appState.styleBuilderRules[0] = sbNormalizeStyle({id: "one", columns: [{source: "audio", field: "language"}], operator: "eq", values: ["en"]});
        renderStyleBuilderRows();
        row("one").querySelector('[data-action="open-columns"]').click();
        document.querySelector('[data-columns-source="text"]').click();
        document.querySelector('[data-columns-field="text.forced"]').click();
        expect(row("one").querySelector(".columns-picker-trigger").textContent).toContain("+1");
        expect(appState.styleBuilderRules[0]).toMatchObject({operator: "eq", values: ["en"]});

        document.querySelector('[data-columns-only="text.forced"]').click();
        expect(appState.styleBuilderRules[0].columns).toEqual([{source: "text", field: "forced"}]);
        expect(document.activeElement).toBe(row("one").querySelector('[data-action="open-columns"]'));
    });
});
