/**
 * Hide Preset and Show Preset in the three builders' menus, and what the toolbar lists after.
 *
 * Mirrors: web/assets/js/app/preset-hide.js, web/assets/js/app/preset-list-sync.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import "app/builder-actions";
import {getCombobox, initComboboxAuto} from "app/combobox";
import {syncPresetHideEntry} from "app/preset-hide";
import {appState} from "app/state";
import {renderStylePresetSelect} from "app/style-builder";

installActionDelegation();

const KINDS = /** @type {Array<"column"|"filter"|"style">} */ (["column", "filter", "style"]);
const MENU = {column: "Columns", filter: "Filters", style: "Styles"};
const PAGE_INPUT = {column: "column-preset-id", filter: "preset-id", style: "style-preset-ids"};

/** @type {ReturnType<typeof vi.fn>} */
let request;
/** @type {ReturnType<typeof vi.fn>} */
let ajax;

/** @param {string} kind @param {boolean} hidden */
function presets(kind, hidden) {
    const body = {column: {columns: []}, filter: {rules: []}, style: {styles: []}}[kind];
    return [
        {id: "1", name: "Wide", is_system: false, is_hidden: false, ...body},
        {id: "2", name: "Archive", is_system: false, is_hidden: hidden, ...body},
    ];
}

/**
 * The toolbar control and the builder of one kind, with the builder on preset 2.
 * @param {"column"|"filter"|"style"} kind
 * @param {string} shown what the table shows
 */
function render(kind, shown) {
    const multi = kind === "style" ? ',"multiSelect":true,"clearValue":"__none__","separators":["__all__","__none__"],"closeOnSelect":false' : "";
    document.body.innerHTML = `
        <div id="media-table-wrapper"></div>
        <div id="${kind}-preset-combo" data-combo='{"options":[],"value":""${multi}}'></div>
        <input id="${PAGE_INPUT[kind]}" value="${shown}">
        <div id="${kind}-builder-modal" data-view="default" data-builder="${kind}">
            <div id="${kind}-builder-panel"></div>
            <div id="${kind}-builder-preset-combo" data-combo='{"options":[],"value":""}'></div>
            <input id="${kind}-builder-preset-id" value="2">
            <input id="${kind}-builder-name" value="Archive edited">
            <button data-action="builder.toggle-hamburger" type="button">Menu</button>
            <div id="${kind}-builder-hamburger-menu" hidden>
                <button id="${kind}-builder-hide" type="button" data-action="builder.hide-preset">Hide Preset</button>
                <button id="${kind}-builder-show" type="button" hidden data-action="builder.show-preset">Show Preset</button>
            </div>
            <div id="${kind}-builder-status"></div>
        </div>`;
    initComboboxAuto();
}

/** @param {string} kind @returns {string[]} */
function menuValues(kind) {
    return getCombobox(kind + "-preset-combo").getOptions().map((option) => option.value).filter((value) => !value.startsWith("__"));
}

/** @param {"column"|"filter"|"style"} kind @param {string} shown @param {boolean} hidden */
function open(kind, shown, hidden) {
    render(kind, shown);
    appState[kind + "Presets"] = presets(kind, hidden);
    appState.currentColumnPresetId = kind === "column" ? shown : "";
    appState.currentFilterPresetId = kind === "filter" ? shown : "";
    appState.activeStylePresetIds = kind === "style" ? [shown] : [];
    request.mockImplementation((/** @type {string} */ url, /** @type {*} */ options) => {
        const form = new URLSearchParams(String(options?.body ?? ""));
        return Promise.resolve(new Response(JSON.stringify({
            ok: true,
            data: {presets: presets(kind, form.get("hidden") === "1")},
        }), {status: 200, headers: {"Content-Type": "application/json"}}));
    });
}

beforeEach(() => {
    request = vi.fn();
    vi.stubGlobal("fetch", request);
    ajax = vi.fn(() => Promise.resolve());
    window.htmx = /** @type {any} */ ({ajax, process: () => {}, trigger: () => {}});
    appState.columnBuilderMode = "edit";
});

afterEach(() => {
    vi.unstubAllGlobals();
    delete window.htmx;
    document.body.innerHTML = "";
});

describe.each(KINDS)("the %s builder's menu", (kind) => {
    it("offers Hide Preset on a shown preset and Show Preset on a hidden one", () => {
        open(kind, "1", false);
        syncPresetHideEntry(kind);
        expect([document.getElementById(kind + "-builder-hide").hidden, document.getElementById(kind + "-builder-show").hidden]).toEqual([false, true]);

        appState[kind + "Presets"] = presets(kind, true);
        syncPresetHideEntry(kind);
        expect([document.getElementById(kind + "-builder-hide").hidden, document.getElementById(kind + "-builder-show").hidden]).toEqual([true, false]);
    });

    it("turns Hide Preset off for a draft that is not saved", () => {
        open(kind, "1", false);
        document.getElementById(kind + "-builder-preset-id").value = "";
        syncPresetHideEntry(kind);

        expect(document.getElementById(kind + "-builder-hide").disabled).toBe(true);
    });

    it("hides the preset from the toolbar's menu and keeps it in the builder's list, last", async () => {
        open(kind, "1", false);

        document.getElementById(kind + "-builder-hide").click();
        await vi.waitFor(() => expect(document.getElementById(kind + "-builder-status").textContent).toContain(`Preset hidden from the ${MENU[kind]} menu.`));

        const [url, options] = request.mock.calls[0];
        const form = new URLSearchParams(String(options.body));
        expect([url, form.get("preset_id"), form.get("hidden")]).toEqual([`/ui/media/${kind}-presets/hidden`, "2", "1"]);
        expect(menuValues(kind)).toEqual(["1"]);
        expect(getCombobox(kind + "-builder-preset-combo").getOptions()).toEqual([
            {value: "1", label: "Wide"},
            {value: "2", label: "Archive", group: "Hidden"},
        ]);
        expect(getCombobox(kind + "-builder-preset-combo").getValue()).toBe("2");
        expect(document.getElementById(kind + "-builder-name").value).toBe("Archive edited");
        expect(document.getElementById(PAGE_INPUT[kind]).value).toBe("1");
        expect(ajax).not.toHaveBeenCalled();
    });

    it("keeps a preset the table is showing in the menu, and the table as it was", async () => {
        open(kind, "2", false);

        document.getElementById(kind + "-builder-hide").click();
        await vi.waitFor(() => expect(document.getElementById(kind + "-builder-status").textContent).toContain("Preset hidden"));

        expect(menuValues(kind)).toEqual(["2", "1"]);
        expect(getCombobox(kind + "-preset-combo").getOptions().find((option) => option.value === "2").badge).toBe("Hidden");
        expect(document.getElementById(PAGE_INPUT[kind]).value).toBe("2");
        expect(ajax).not.toHaveBeenCalled();
    });

    it("shows it again", async () => {
        open(kind, "1", true);

        document.getElementById(kind + "-builder-show").click();
        await vi.waitFor(() => expect(document.getElementById(kind + "-builder-status").textContent).toContain(`Preset shown in the ${MENU[kind]} menu.`));

        expect(new URLSearchParams(String(request.mock.calls[0][1].body)).get("hidden")).toBe("0");
        expect(menuValues(kind)).toEqual(["2", "1"]);
    });

    it("says why when the server refuses, and changes nothing", async () => {
        open(kind, "1", false);
        request.mockResolvedValue(new Response(JSON.stringify({ok: false, error: "Unknown preset id: 2"}), {status: 400, headers: {"Content-Type": "application/json"}}));

        document.getElementById(kind + "-builder-hide").click();
        await vi.waitFor(() => expect(document.body.textContent).toContain("Unknown preset id: 2"));

        expect(appState[kind + "Presets"][1].is_hidden).toBe(false);
    });
});

describe("All Styles", () => {
    /** The set All Styles names has changed, so the table it draws has too. */
    it("reloads the table when a style is hidden or shown under it", async () => {
        open("style", "__all__", false);

        document.getElementById("style-builder-hide").click();
        await vi.waitFor(() => expect(ajax).toHaveBeenCalledTimes(1));

        expect(menuValues("style")).toEqual(["1"]);
        expect(appState.activeStylePresetIds).toEqual(["__all__"]);
    });

    /** Consolidating would drop the hidden style, which All Styles leaves out. */
    it("is not chosen for a person who checks every style beside a hidden one", () => {
        open("style", "2", true);
        renderStylePresetSelect();
        const combo = getCombobox("style-preset-combo");
        combo.open();

        document.querySelector('#style-preset-combo .combobox-option[data-value="1"]').click();

        expect(combo.getValue()).toEqual(["2", "1"]);
    });

    it("is chosen when every listed style is checked and the hidden one is not", () => {
        open("style", "2", true);
        renderStylePresetSelect();
        getCombobox("style-preset-combo").open();

        document.querySelector('#style-preset-combo .combobox-option[data-value="2"]').click();
        document.querySelector('#style-preset-combo .combobox-option[data-value="1"]').click();

        expect(getCombobox("style-preset-combo").getValue()).toEqual(["__all__"]);
    });
});
