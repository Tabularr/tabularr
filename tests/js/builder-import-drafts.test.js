/**
 * A builder's export of a draft, and a draft that holds a library by name. Import opens the review,
 * whose tests are preset-check.test.js and preset-review.test.js.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {openStyleExport, renderStyleBuilderRows, saveStylePreset, sbNormalizeStyle} from "app/style-builder";
import {toast} from "app/toast";
import {appState} from "app/state";

function responseFor(id, presets) {
    return {
        ok: true,
        status: 200,
        headers: {get: () => "application/json"},
        json: () => Promise.resolve({
            ok: true,
            data: {saved_preset_id: id, presets},
        }),
    };
}

/** The server's answer to the check of a pasted preset, which is the preset itself unless told otherwise. */
function answerCheck(answer = {}, status = 200) {
    global.fetch = vi.fn().mockImplementation((url, options) => {
        const body = new URLSearchParams(String(options.body || ""));
        return Promise.resolve({
            ok: status === 200,
            status,
            headers: {get: () => "application/json"},
            json: () => {
                if (status !== 200) {
                    return Promise.resolve({ok: false, ...answer});
                }
                const {name, config} = JSON.parse(body.get("file"));
                return Promise.resolve({ok: true, data: {name, config, notes: [], made_with: "", ...answer}});
            },
        });
    });
}

function postedBody() {
    const options = /** @type {RequestInit} */ (global.fetch.mock.calls[0][1]);
    return new URLSearchParams(String(options.body || ""));
}

describe("portable preset imports", () => {
    beforeEach(() => {
        window.htmx = {ajax: () => Promise.resolve(), process: () => {}};
        appState.csrfToken = "";
        appState.columnPresets = [{id: "1", name: "Default columns", columns: []}];
        appState.filterPresets = [{id: "2", name: "Default filter", rules: []}];
        appState.stylePresets = [{id: "3", name: "Default styles", styles: []}];
        appState.activeStylePresetIds = [];
        appState._fieldPopulationFetching = new Set();
        answerCheck();
    });

    afterEach(() => {
        vi.restoreAllMocks();
        document.body.replaceChildren();
        delete window.htmx;
    });

    /** @param {"column"|"filter"|"style"} type @param {*} payload */
    function importView(type, payload) {
        document.body.innerHTML = `
            <div id="${type}-builder-modal" data-view="import"></div>
            <textarea id="${type}-builder-import-textarea"></textarea>
            <div id="${type}-builder-import-status"></div>
            <div id="${type}-builder-notes" hidden></div>
            <div id="${type}-builder-status"></div>
            <div id="${type}-builder-rows"></div>
            <input id="${type}-builder-preset-id" value="3">
            <input id="${type}-builder-name" value="Loaded before">
        `;
        document.getElementById(type + "-builder-import-textarea").value = JSON.stringify(payload);
    }

    it("exports a style draft as the file the server writes of it, which names its libraries", async () => {
        const file = {version: 1, made_with: "0.1.0-beta", preset_type: "style", name: "Loaded before", config: {styles: []}};
        importView("style", {});
        global.fetch = vi.fn().mockResolvedValue({ok: true, status: 200, headers: {get: () => "application/json"}, json: () => Promise.resolve({ok: true, data: file})});
        document.body.insertAdjacentHTML("beforeend", '<textarea id="style-builder-export-textarea"></textarea>');

        await openStyleExport();

        expect(String(global.fetch.mock.calls[0][0])).toBe("/ui/media/style-presets/export");
        expect(JSON.parse(document.getElementById("style-builder-export-textarea").value)).toEqual(file);
    });

    it("keeps a style unsaved while a typed library is the name of none", async () => {
        document.body.innerHTML = '<input id="style-builder-name" value="One"><input id="style-builder-preset-id" value=""><div id="style-builder-rows"></div>';
        appState.styleBuilderCatalog = [{group: "file", label: "File", fields: [{field: "library_id", label: "Library", value_type: "id_map", lookup_type: "libraries", operators: ["eq"]}]}];
        appState.filterLookupData = {libraries: [{id: 1, name: "Movies"}, {id: 2, name: "1984"}]};
        appState.styleBuilderRules = [sbNormalizeStyle({id: "a", columns: [{source: "file", field: "library_id"}], operator: "eq", values: [], decoration: {}})];
        global.fetch = vi.fn().mockResolvedValue(responseFor("12", []));
        const warning = vi.spyOn(toast, "warning").mockImplementation(() => {});
        renderStyleBuilderRows();

        document.querySelector("#style-builder-rows .token-field-text").value = "1";
        await saveStylePreset();
        expect(global.fetch).not.toHaveBeenCalled();
        expect(warning).toHaveBeenCalledTimes(1);

        document.querySelector("#style-builder-rows .token-field-text").value = "1984";
        await saveStylePreset();
        expect(JSON.parse(postedBody().get("config_json")).styles[0].values).toEqual(["2"]);
        warning.mockRestore();
    });
});
