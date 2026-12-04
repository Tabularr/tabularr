/**
 * Whether a builder's preset list takes a choice is decided in one place, after every change
 * to the list.
 *
 * Mirrors: web/assets/js/app/builder-modes.js, and the column, filter and style builders that
 * call it.
 *
 * The case that kept coming back: a page with no presets opens a builder, a template is
 * imported, and the builder's preset dropdown stays disabled. Each builder decided the state
 * when it rendered, and the import's refresh of the list never asked again.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {presetListEnabled} from "app/builder-modes";
import {initComboboxAuto} from "app/combobox";
import {openColumnBuilder} from "app/column-builder";
import {openFilterBuilder} from "app/filter-builder";
import {appState} from "app/state";
import {openStyleBuilder} from "app/style-builder";
import {importTemplates} from "app/template-import";

/** The template each builder imports, and the preset the save answers with. */
const CASES = {
    column: {
        open: () => openColumnBuilder(null),
        template: {id: "anime", name: "Anime", config: [{key: "file.filename", enabled: true}]},
        saved: {id: "21", name: "Anime", columns: [{key: "file.filename", enabled: true}]},
    },
    filter: {
        open: () => openFilterBuilder(),
        template: {id: "anime", name: "Anime", config: {rules: [], additional_files: ""}},
        saved: {id: "22", name: "Anime", rules: []},
    },
    style: {
        open: () => openStyleBuilder(""),
        template: {id: "anime", name: "Anime", config: []},
        saved: {id: "23", name: "Anime", styles: []},
    },
};

/** @param {unknown} body @returns {Response} */
function json(body) {
    return new Response(JSON.stringify(body), {status: 200, headers: {"Content-Type": "application/json"}});
}

/**
 * Renders the parts of a builder modal the open, the list and the import touch.
 *
 * @param {"column"|"filter"|"style"} type
 */
function renderBuilder(type) {
    document.body.innerHTML = `
        <div id="${type}-builder-panel"></div>
        <div id="${type}-builder-modal" hidden>
            <div class="modal-body"><div class="shared-builder-default-only">
                <div id="${type}-builder-preset-combo" data-combo='{"options":[],"value":""}'></div>
                <input id="${type}-builder-preset-id" value="">
                <input id="${type}-builder-name" value="">
                <div id="${type}-builder-rows"></div>
            </div></div>
            <div id="${type}-builder-status"></div>
            <div id="${type}-builder-templates-status"></div>
            <button id="${type}-builder-templates-import" type="button">Import</button>
            <div class="modal-footer"></div>
        </div>`;
    initComboboxAuto();
}

/** @param {"column"|"filter"|"style"} type @returns {boolean} */
function listDisabled(type) {
    const input = document.querySelector(`#${type}-builder-preset-combo input`);
    if (!(input instanceof HTMLInputElement)) {
        throw new Error(`The ${type} builder's preset list did not render.`);
    }
    return input.disabled;
}

describe("a template imported into a builder with no presets", () => {
    beforeEach(() => {
        window.htmx = /** @type {any} */ ({ajax: () => Promise.resolve(), process: () => {}, trigger: () => {}});
        appState.columnPresets = [];
        appState.filterPresets = [];
        appState.stylePresets = [];
        appState.activeStylePresetIds = [];
        appState.currentFilterPresetId = "";
        appState.currentColumnPresetId = "";
        appState.fieldPopulation = {};
        appState._fieldPopulationFetching = new Set();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = "";
        delete window.htmx;
    });

    it.each(/** @type {Array<"column"|"filter"|"style">} */ (["column", "filter", "style"]))(
        "makes the %s builder's preset list usable",
        async (type) => {
            const {open, template, saved} = CASES[type];
            vi.stubGlobal("fetch", vi.fn((/** @type {string} */ url) => {
                if (url === "/ui/media/column-catalog") {
                    return Promise.resolve(json({ok: true, data: {metadata: [], groups: []}}));
                }
                if (url === "/ui/media/condition-catalog") {
                    return Promise.resolve(json({ok: true, data: []}));
                }
                if (url === `/ui/media/${type}-presets/save`) {
                    return Promise.resolve(json({ok: true, data: {saved_preset_id: saved.id, presets: [saved]}}));
                }
                return Promise.resolve(json({ok: true, data: {}}));
            }));
            renderBuilder(type);

            await open();
            expect(listDisabled(type)).toBe(true);

            appState.presetTemplates[type] = [template];
            appState.templateImportIds[type] = [template.id];
            expect(await importTemplates(type, [template.id])).toBe(true);

            expect(listDisabled(type)).toBe(false);
        },
    );
});

describe("presetListEnabled", () => {
    it("takes no choice from an empty list", () => {
        expect(presetListEnabled({presetCount: 0, editing: false, draftHeld: false})).toBe(false);
    });

    it("takes a choice while the builder edits a saved preset", () => {
        expect(presetListEnabled({presetCount: 2, editing: true, draftHeld: false})).toBe(true);
    });

    it("takes a choice in a builder that holds no draft the person started", () => {
        expect(presetListEnabled({presetCount: 1, editing: false, draftHeld: false})).toBe(true);
    });

    it("keeps a new draft from being switched away", () => {
        expect(presetListEnabled({presetCount: 3, editing: false, draftHeld: true})).toBe(false);
    });
});
