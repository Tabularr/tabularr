/**
 * The Merge Presets view of the column and style builders: what it checks, the order, what it
 * saves and hides, and what the table shows after.
 *
 * Mirrors: web/assets/js/app/preset-merge.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import "app/builder-actions";
import {initComboboxAuto} from "app/combobox";
import {openPresetMerge, syncPresetMergeEntry} from "app/preset-merge";
import {appState} from "app/state";
import {sbNormalizeStyle} from "app/style-builder";
import {toast} from "app/toast";

installActionDelegation();

const KINDS = /** @type {Array<"column"|"style">} */ (["column", "style"]);

/** @type {ReturnType<typeof vi.fn>} */
let request;

const style = (id, field) => ({id, enabled: true, columns: [{source: "file", field}], operator: "is_not_null", values: [], when: [], decoration: {icon: "fa-star"}});
const column = (key, more = {}) => ({key, label: key, format: "auto", width: "auto", pinned: false, wrap: false, enabled: true, ...more});

/** Three saved presets, the third hidden. @param {"column"|"style"} kind */
function presets(kind) {
    const bodies = kind === "style"
        ? [{styles: [style("a", "file_size")]}, {styles: [style("a", "filename")]}, {styles: [style("c", "file_size")]}]
        : [{columns: [column("file.filename", {pinned: true})]}, {columns: [column("file.file_size", {sort: "desc"}), column("file.filename")]}, {columns: [column("title.title")]}];
    return [
        {id: "1", name: "One", is_system: false, is_hidden: false, ...bodies[0]},
        {id: "2", name: "Two <b>", is_system: false, is_hidden: false, ...bodies[1]},
        {id: "3", name: "Three", is_system: false, is_hidden: true, ...bodies[2]},
    ];
}

/** @param {"column"|"style"} kind @param {string} editedId */
function render(kind, editedId) {
    const multi = kind === "style" ? ",\"multiSelect\":true,\"clearValue\":\"__none__\",\"separators\":[\"__all__\",\"__none__\"],\"closeOnSelect\":false" : "";
    document.body.innerHTML = `
        <div id="media-table-wrapper"></div>
        <div id="${kind}-preset-combo" data-combo='{"options":[],"value":""${multi}}'></div>
        <input id="${kind === "style" ? "style-preset-ids" : "column-preset-id"}" value="">
        <input id="filter-sort" value="file.file_mtime"><input id="filter-dir" value="desc">
        <div id="${kind}-builder-modal" data-view="default" data-builder="${kind}">
            <div id="${kind}-builder-panel"></div>
            <div id="${kind}-builder-preset-combo" data-combo='{"options":[],"value":""}'></div>
            <input id="${kind}-builder-preset-id" value="${editedId}">
            <input id="${kind}-builder-name" value="">
            <div id="${kind}-builder-hamburger-menu" hidden><button id="${kind}-builder-merge-open" type="button" data-action="builder.open-merge"></button></div>
            <div id="${kind}-builder-rows"></div>
            <div id="${kind}-builder-merge-list"></div>
            <input id="${kind}-builder-merge-name" data-action-input="builder.merge-name">
            <input id="${kind}-builder-merge-hide" type="checkbox" data-action-change="builder.merge-hide">
            <p id="${kind}-builder-merge-description"></p>
            <div><div id="${kind}-builder-merge-note" hidden></div></div>
            <div id="${kind}-builder-merge-empty" hidden></div>
            <div id="${kind}-builder-merge-rows"></div>
            <button id="${kind}-builder-merge-back" type="button" data-action="builder.leave-merge"></button>
            <span id="${kind}-builder-merge-count"></span>
            <span id="${kind}-builder-merge-status"></span>
            <button id="${kind}-builder-merge-save" type="button" data-action="builder.merge-presets"><i></i>Merge Presets</button>
        </div>`;
    initComboboxAuto();
    appState[kind + "Presets"] = presets(kind);
}

/** @param {"column"|"style"} kind @param {string} part */
const el = (kind, part) => document.getElementById(`${kind}-builder-merge-${part}`);

/** @param {"column"|"style"} kind @returns {string[]} the checked presets in order */
const order = (kind) => [...el(kind, "list").querySelectorAll("[data-merge-item]")].map((item) => item.dataset.presetId);

/** @param {"column"|"style"} kind @param {string} id */
function toggle(kind, id) {
    el(kind, "list").querySelector(`input[data-preset-id="${id}"]`).click();
}

/** Answers a save with a fourth preset and a hide with the preset hidden. @param {"column"|"style"} kind @param {(url: string, form: URLSearchParams) => boolean} [accepts] */
function answer(kind, accepts = () => true) {
    let list = presets(kind);
    request.mockImplementation((/** @type {string} */ url, /** @type {*} */ options) => {
        // Only the preset endpoints answer. A field lookup of the rows stays in flight.
        if (!url.includes("-presets/")) {
            return new Promise(() => {});
        }
        const form = new URLSearchParams(String(options?.body ?? ""));
        const ok = accepts(url, form);
        if (ok && url.endsWith("/save")) {
            list = [...list, {id: "4", name: form.get("name"), is_system: false, is_hidden: false, styles: [], columns: JSON.parse(form.get("columns_json") || "[]")}];
        } else if (ok && url.endsWith("/hidden")) {
            list = list.map((preset) => preset.id === form.get("preset_id") ? {...preset, is_hidden: true} : preset);
        }
        return Promise.resolve(new Response(JSON.stringify(ok
            ? {ok: true, data: {presets: list, ...(url.endsWith("/save") ? {saved_preset_id: "4"} : {})}}
            : {ok: false, error: "No room"}), {status: ok ? 200 : 422, headers: {"Content-Type": "application/json"}}));
    });
}

/** @param {string} suffix @returns {URLSearchParams[]} the forms posted to an address */
const posts = (suffix) => request.mock.calls.filter(([url]) => String(url).endsWith(suffix)).map(([, options]) => new URLSearchParams(String(options.body)));

beforeEach(() => {
    request = vi.fn(() => new Promise(() => {}));
    vi.stubGlobal("fetch", request);
    window.htmx = /** @type {any} */ ({ajax: vi.fn(() => Promise.resolve()), process: () => {}, trigger: () => {}});
    appState._fieldPopulationFetching = new Set();
    appState.styleBuilderDirty = false;
    appState.columnBuilderDirty = false;
    appState.columnBuilderMode = "edit";
    appState.activeStylePresetIds = [];
    appState.currentColumnPresetId = "";
    appState.columnSortKeys = {"file.file_size": "file.file_size"};
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    delete window.htmx;
    document.body.innerHTML = "";
});

describe.each(KINDS)("the %s builder's merge", (kind) => {
    it("is offered with two saved presets and not with one", () => {
        render(kind, "1");
        syncPresetMergeEntry(kind);
        expect(el(kind, "open").disabled).toBe(false);

        appState[kind + "Presets"] = presets(kind).filter((preset) => preset.id === "1");
        syncPresetMergeEntry(kind);
        expect(el(kind, "open").disabled).toBe(true);
    });

    it("opens with the preset the builder edits checked, and no preset for a draft", () => {
        render(kind, "2");
        openPresetMerge(kind);
        expect(order(kind)).toEqual(["2"]);
        expect(document.getElementById(kind + "-builder-modal").dataset.view).toBe("merge");
        expect(el(kind, "save").disabled).toBe(true);
        expect(el(kind, "list").textContent).toContain("Two <b>");
        expect(el(kind, "list").querySelector("b")).toBeNull();

        render(kind, "");
        openPresetMerge(kind);
        expect(order(kind)).toEqual([]);
        expect(el(kind, "empty").textContent).toContain("No preset is checked.");
        expect([el(kind, "empty").hidden, el(kind, "rows").hidden]).toEqual([false, true]);

        toggle(kind, "1");
        expect([el(kind, "empty").hidden, el(kind, "rows").hidden]).toEqual([true, false]);
    });

    it("says when the checked presets hold nothing", () => {
        render(kind, "");
        appState[kind + "Presets"] = presets(kind).map((preset) => ({...preset, styles: [], columns: []}));
        openPresetMerge(kind);
        toggle(kind, "1");
        toggle(kind, "2");
        expect(el(kind, "empty").textContent).toContain(`The checked presets hold no ${kind}s.`);
    });

    it("leaves the builder alone when it was closed while the save ran", async () => {
        render(kind, "1");
        answer(kind);
        const rows = kind === "style" ? "styleBuilderRules" : "columnBuilderColumns";
        openPresetMerge(kind);
        toggle(kind, "2");
        el(kind, "save").click();
        // The person closes the builder, opens another preset, and edits it.
        const modal = document.getElementById(kind + "-builder-modal");
        const theirs = [kind === "style" ? sbNormalizeStyle(style("theirs", "filename")) : column("title.title")];
        modal.dataset.view = "default";
        document.getElementById(kind + "-builder-preset-id").value = "3";
        appState[rows] = theirs;
        appState[kind + "BuilderDirty"] = true;
        await vi.waitFor(() => expect(posts("/hidden")).toHaveLength(2));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(appState[rows]).toBe(theirs);
        expect(document.getElementById(kind + "-builder-preset-id").value).toBe("3");
        expect(appState[kind + "BuilderDirty"]).toBe(true);
    });

    it("stays closed when it was closed while the save ran", async () => {
        render(kind, "1");
        answer(kind);
        openPresetMerge(kind);
        toggle(kind, "2");
        el(kind, "save").click();
        document.getElementById(kind + "-builder-modal").hidden = true;
        await vi.waitFor(() => expect(posts("/hidden")).toHaveLength(2));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(document.getElementById(kind + "-builder-modal").hidden).toBe(true);
    });

    it("keeps the merge and names an original that could not be hidden", async () => {
        const warning = vi.spyOn(toast, "warning").mockImplementation(() => /** @type {any} */ (null));
        render(kind, "1");
        answer(kind, (url, form) => !url.endsWith("/hidden") || form.get("preset_id") !== "2");
        openPresetMerge(kind);
        toggle(kind, "2");
        el(kind, "save").click();
        await vi.waitFor(() => expect(warning).toHaveBeenCalledWith("Could not hide Two <b>."));

        expect(appState[kind + "Presets"].map((preset) => [preset.id, preset.is_hidden]).filter(([id]) => ["1", "2", "4"].includes(id))).toEqual([["1", true], ["2", false], ["4", false]]);
    });

    it("drops a preset that is gone when the save is pressed, and saves nothing", () => {
        render(kind, "1");
        openPresetMerge(kind);
        toggle(kind, "2");
        appState[kind + "Presets"] = presets(kind).filter((preset) => preset.id !== "2");
        el(kind, "save").click();

        expect(posts("/save")).toEqual([]);
        expect(order(kind)).toEqual(["1"]);
        expect(el(kind, "save").disabled).toBe(true);
    });

    it("lists hidden presets under their heading and never the built-in one", () => {
        render(kind, "1");
        openPresetMerge(kind);

        expect([...el(kind, "list").querySelectorAll("h3")].map((heading) => heading.textContent)).toEqual(["Merge in This Order", "Other Presets", "Hidden"]);
        expect(el(kind, "list").textContent).not.toContain("Default");
    });

    it("orders by checking and by Alt and an arrow key, with focus staying on the handle", () => {
        render(kind, "1");
        openPresetMerge(kind);
        toggle(kind, "3");
        toggle(kind, "2");
        expect(order(kind)).toEqual(["1", "3", "2"]);
        expect(el(kind, "count").textContent).toBe("3 selected");

        const handle = el(kind, "list").querySelector("[data-preset-id=\"2\"] [draggable]");
        handle.dispatchEvent(new KeyboardEvent("keydown", {key: "ArrowUp", altKey: true, bubbles: true}));
        expect(order(kind)).toEqual(["1", "2", "3"]);
        expect(document.activeElement?.closest("[data-merge-item]").dataset.presetId).toBe("2");

        toggle(kind, "1");
        expect(order(kind)).toEqual(["2", "3"]);
    });

    it("waits for two presets and a name", () => {
        render(kind, "1");
        openPresetMerge(kind);
        toggle(kind, "2");
        expect(el(kind, "save").disabled).toBe(false);

        el(kind, "name").value = "  ";
        el(kind, "name").dispatchEvent(new Event("input", {bubbles: true}));
        expect(el(kind, "save").disabled).toBe(true);
    });

    it("gives the builder its own rows back on Back", () => {
        render(kind, "1");
        const rows = kind === "style" ? "styleBuilderRules" : "columnBuilderColumns";
        const held = [kind === "style" ? sbNormalizeStyle(style("mine", "filename")) : column("file.file_path")];
        appState[rows] = held;
        openPresetMerge(kind);
        toggle(kind, "2");
        el(kind, "back").click();

        expect(appState[rows]).toEqual(held);
        expect(document.getElementById(kind + "-builder-modal").dataset.view).toBe("default");
    });

    it("saves a new preset, hides the originals that were shown, and leaves them otherwise alone", async () => {
        render(kind, "1");
        answer(kind);
        openPresetMerge(kind);
        toggle(kind, "2");
        toggle(kind, "3");
        el(kind, "name").value = "All of It";
        el(kind, "save").click();
        await vi.waitFor(() => expect(posts("/hidden")).toHaveLength(2));

        expect(posts("/save")).toHaveLength(1);
        const [form] = posts("/save");
        expect([form.get("name"), form.get("preset_id")]).toEqual(["All of It", ""]);
        expect(posts("/hidden").map((hidden) => [hidden.get("preset_id"), hidden.get("hidden")])).toEqual([["1", "1"], ["2", "1"]]);
        if (kind === "style") {
            expect(JSON.parse(form.get("config_json")).styles.map((saved) => [saved.id, saved.columns[0].field])).toEqual([["a", "file_size"], ["a_2", "filename"], ["c", "file_size"]]);
        } else {
            expect(JSON.parse(form.get("columns_json")).map((saved) => [saved.key, saved.pinned, saved.sort])).toEqual([
                ["file.filename", true, undefined], ["file.file_size", false, "desc"], ["title.title", false, undefined],
            ]);
        }
    });

    it("says which originals it hid, because they are later found under Hidden", async () => {
        const success = vi.spyOn(toast, "success").mockImplementation(() => /** @type {any} */ (null));
        render(kind, "1");
        answer(kind);
        openPresetMerge(kind);
        toggle(kind, "2");
        toggle(kind, "3");
        el(kind, "name").value = "All of It";
        el(kind, "save").click();
        await vi.waitFor(() => expect(success).toHaveBeenCalled());

        const menu = kind === "style" ? "Styles" : "Columns";
        expect(success.mock.calls[0][0]).toBe(`3 presets merged into \u2068All of It\u2069. One and Two <b> are now hidden from the ${menu} menu.`);
    });

    it("says nothing is hidden with Hide the Originals off", async () => {
        const success = vi.spyOn(toast, "success").mockImplementation(() => /** @type {any} */ (null));
        render(kind, "1");
        answer(kind);
        openPresetMerge(kind);
        toggle(kind, "2");
        el(kind, "hide").checked = false;
        el(kind, "name").value = "Both";
        el(kind, "save").click();
        await vi.waitFor(() => expect(success).toHaveBeenCalled());

        expect(success.mock.calls[0][0]).toBe("2 presets merged into \u2068Both\u2069.");
    });

    it("hides nothing with Hide the Originals off", async () => {
        render(kind, "1");
        answer(kind);
        openPresetMerge(kind);
        toggle(kind, "2");
        el(kind, "hide").checked = false;
        el(kind, "save").click();
        await vi.waitFor(() => expect(posts("/save")).toHaveLength(1));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(posts("/hidden")).toEqual([]);
    });

    it("stays open and changes nothing when the save fails", async () => {
        render(kind, "1");
        answer(kind, () => false);
        appState.activeStylePresetIds = ["1"];
        appState.currentColumnPresetId = "1";
        openPresetMerge(kind);
        toggle(kind, "2");
        el(kind, "save").click();
        await vi.waitFor(() => expect(el(kind, "status").textContent).toContain("No room"));

        expect(posts("/hidden")).toEqual([]);
        expect(document.getElementById(kind + "-builder-modal").dataset.view).toBe("merge");
        expect(el(kind, "save").disabled).toBe(false);
        expect([appState.activeStylePresetIds, appState.currentColumnPresetId]).toEqual([["1"], "1"]);
    });

    it("says what a preset lost before it merges the rest", () => {
        render(kind, "1");
        const preset = appState[kind + "Presets"].find((entry) => String(entry.id) === "2");
        preset.notes = ["Style 1: “<b>x</b>” is not a color. Its text color was removed."];
        openPresetMerge(kind);
        expect(el(kind, "note").textContent).not.toContain("does not draw");
        toggle(kind, "2");
        expect(el(kind, "note").textContent.replaceAll(" ", " ")).toContain("is merged without the parts this version does not draw. Style 1: “<b>x</b>” is not a color.");
        expect(el(kind, "note").querySelector("b")).toBeNull();
    });

    it("keeps an unsaved edit, says it is left out, and returns to it", async () => {
        render(kind, "1");
        answer(kind);
        const rows = kind === "style" ? "styleBuilderRules" : "columnBuilderColumns";
        const held = [kind === "style" ? sbNormalizeStyle(style("mine", "filename")) : column("file.file_path")];
        appState[rows] = held;
        appState[kind + "BuilderDirty"] = true;
        openPresetMerge(kind);
        toggle(kind, "2");
        expect(el(kind, "note").textContent).toContain("Your unsaved changes to One are left out.");

        el(kind, "save").click();
        await vi.waitFor(() => expect(document.getElementById(kind + "-builder-modal").dataset.view).toBe("default"));
        expect(appState[rows]).toEqual(held);
        expect(appState[kind + "BuilderDirty"]).toBe(true);
    });
});

describe("the style merge", () => {
    it("says which presets the order matters for, and that no order matters otherwise", () => {
        render("style", "1");
        openPresetMerge("style");
        toggle("style", "2");
        expect(el("style", "note").textContent).toContain("every order draws the same");

        toggle("style", "3");
        expect(el("style", "note").textContent).toContain("The order matters for One and Three.");
        expect(el("style", "rows").textContent).toContain("after \u2068One\u2069 on 1 column");
    });

    it("warns when All Styles would try a part after a preset that is not merged", () => {
        render("style", "1");
        appState.stylePresets = presets("style").map((preset) => ({...preset, is_hidden: false}));
        appState.activeStylePresetIds = ["__all__"];
        openPresetMerge("style");
        toggle("style", "2");
        expect(el("style", "note").textContent).toContain("In the table, Three then comes before One.");

        el("style", "hide").click();
        expect(el("style", "note").textContent).not.toContain("In the table");
    });

    it("warns when a part moves past a preset the table shows by name", () => {
        render("style", "1");
        appState.activeStylePresetIds = ["2", "3", "1"];
        openPresetMerge("style");
        toggle("style", "2");
        expect(el("style", "note").textContent).toContain("In the table, One then comes before Three.");
    });

    it("fetches the table only when it showed a part", async () => {
        render("style", "1");
        answer("style");
        appState.activeStylePresetIds = ["3"];
        openPresetMerge("style");
        toggle("style", "2");
        el("style", "save").click();
        await vi.waitFor(() => expect(posts("/hidden")).toHaveLength(2));

        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it.each([
        [["2", "8", "1"], ["4", "8"]],
        [["8"], ["8"]],
        [["__all__"], ["__all__"]],
    ])("shows the merged preset in place of its parts: %j becomes %j", async (shown, expected) => {
        render("style", "1");
        answer("style");
        appState.activeStylePresetIds = shown;
        openPresetMerge("style");
        toggle("style", "2");
        el("style", "save").click();
        await vi.waitFor(() => expect(posts("/hidden")).toHaveLength(2));

        expect(appState.activeStylePresetIds).toEqual(expected);
        expect(document.getElementById("style-preset-ids").value).toBe(shown.includes("8") && shown.length === 1 ? "8" : expected.join(","));
    });
});

describe("the column merge", () => {
    it("counts the repeated columns", () => {
        render("column", "1");
        openPresetMerge("column");
        toggle("column", "2");
        expect(el("column", "note").textContent).toMatch(/^1\scolumn is repeated\./);
        expect(el("column", "rows").textContent).toContain("1 more already above");
    });

    it.each([["1", "4", "file.file_size"], ["3", "3", "file.file_mtime"]])("shows the merged preset when the table showed a part: %s becomes %s", async (shown, expected, sort) => {
        render("column", "1");
        answer("column");
        appState.currentColumnPresetId = shown;
        appState.temporaryColumnWidths = {"file.filename": "300"};
        openPresetMerge("column");
        toggle("column", "2");
        el("column", "save").click();
        await vi.waitFor(() => expect(posts("/hidden")).toHaveLength(2));

        expect(appState.currentColumnPresetId).toBe(expected);
        expect(appState.temporaryColumnWidths).toEqual(shown === expected ? {"file.filename": "300"} : {});
        expect(document.getElementById("filter-sort").value).toBe(sort);
    });
});
