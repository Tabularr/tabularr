import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const metadata = [{key: "file.filename", label: "Filename", default_width: "210px", sort_key: "filename", format_options: {auto: "Auto"}}];
const groups = [{key: "file", label: "File", options: [{key: "filename", label: "Filename", column_key: "file.filename"}]}];

/** Supplies a complete JSON response through the normal request boundary. */
function response(data, ok = true) {
    return {ok, status: ok ? 200 : 503, json: async () => data};
}

/** Renders the controls needed by the real builder open and status lifecycle. */
function modal(builder) {
    return `<div id="${builder}-builder-modal" hidden><div id="${builder}-builder-panel">
        <div class="modal-body"><div class="shared-builder-default-only">
        <input id="${builder}-builder-name"><input id="${builder}-builder-preset-id">
        <div id="${builder}-builder-rows"></div></div></div>
        <div class="modal-footer"><div id="${builder}-builder-status"></div>
        <button data-action="builder.close">Close</button><button id="${builder}-builder-save-btn">Save</button></div>
        </div></div>`;
}

describe("deferred builder catalogs", () => {
    beforeEach(() => {
        vi.resetModules();
        document.body.innerHTML = modal("column");
        Object.assign(window.appState, {
            columnMetadata: [], columnBuilderGroups: [], columnBuilderColumns: [], columnPresets: [],
            columnSortKeys: {"file.filename": "filename"},
            fieldPopulation: {"file.filename": true, "file.file_extension": true, "file.file_size": true, "file.file_mtime": true},
        });
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = "";
    });

    it("shows the existing status spinner, loads columns once and keeps them through a bootstrap reparse", async () => {
        let finish;
        const fetch = vi.fn(() => new Promise((resolve) => { finish = resolve; }));
        vi.stubGlobal("fetch", fetch);
        const builder = await import("app/column-builder");
        const opening = builder.openColumnBuilder();
        expect(document.getElementById("column-builder-modal").hidden).toBe(false);
        expect(document.getElementById("column-builder-status").textContent).toContain("Loading catalog");
        expect(document.getElementById("column-builder-status").querySelector(".spinner")).not.toBeNull();
        expect(document.getElementById("column-builder-save-btn").disabled).toBe(true);
        expect(document.querySelector("[data-action='builder.close']").disabled).toBe(false);
        expect(document.querySelector(".column-builder-row")).toBeNull();
        finish(response({ok: true, data: {metadata, groups}}));
        await opening;
        expect(document.querySelector(".column-builder-row")).not.toBeNull();
        expect(document.getElementById("column-builder-save-btn").disabled).toBe(false);
        const {parseBootstrap} = await import("app/bootstrap");
        parseBootstrap();
        expect(window.appState.columnMetadata).toEqual(metadata);
        await builder.closeColumnBuilder();
        await builder.openColumnBuilder();
        expect(fetch.mock.calls.filter(([url]) => url === "/ui/media/column-catalog")).toHaveLength(1);
    });

    it("keeps a failed column open usable and retries after closing", async () => {
        const fetch = vi.fn().mockResolvedValueOnce(response({ok: false, error: "Unavailable"}, false))
            .mockResolvedValueOnce(response({ok: true, data: {metadata, groups}}));
        vi.stubGlobal("fetch", fetch);
        const builder = await import("app/column-builder");
        await builder.openColumnBuilder();
        expect(document.getElementById("column-builder-status").textContent).toContain("Could not load the catalog");
        expect(document.querySelector(".inline-status--error")).not.toBeNull();
        expect(document.querySelector(".column-builder-row")).toBeNull();
        await builder.closeColumnBuilder();
        expect(document.getElementById("column-builder-modal").hidden).toBe(true);
        await builder.openColumnBuilder();
        expect(document.querySelector(".column-builder-row")).not.toBeNull();
        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it("shares an in-flight column request and leaves a closed builder closed", async () => {
        let finish;
        const fetch = vi.fn(() => new Promise((resolve) => { finish = resolve; }));
        vi.stubGlobal("fetch", fetch);
        const builder = await import("app/column-builder");
        const first = builder.openColumnBuilder();
        const second = builder.openColumnBuilder();
        await builder.closeColumnBuilder();
        finish(response({ok: true, data: {metadata, groups}}));
        await Promise.all([first, second]);
        expect(fetch).toHaveBeenCalledTimes(1);
        expect(document.getElementById("column-builder-modal").hidden).toBe(true);
        expect(document.querySelector(".column-builder-row")).toBeNull();
    });

    it("restores the builder's initial focus after the loading controls become usable", async () => {
        const frames = [];
        vi.stubGlobal("requestAnimationFrame", (callback) => {frames.push(callback); return frames.length;});
        document.getElementById("column-builder-modal").hidden = false;
        let finish;
        const result = new Promise((resolve) => {finish = resolve;});
        const {prepareBuilderCatalog} = await import("app/builder-catalogs");
        const ready = prepareBuilderCatalog("column", () => result);
        expect(frames).toHaveLength(0);
        finish({ok: true, data: null, message: "", status: 200});
        await ready;
        expect(frames).toHaveLength(1);
        frames[0]();
        expect(document.activeElement).toBe(document.getElementById("column-builder-name"));
    });

    it.each(["filter", "style"])("shares one condition fetch when %s opens first", async (first) => {
        document.body.innerHTML = modal("filter") + modal("style");
        Object.assign(window.appState, {filterPresets: [], stylePresets: [], filterBuilderCatalog: [], styleBuilderCatalog: [], activeStylePresetIds: []});
        let finish;
        const fetch = vi.fn(() => new Promise((resolve) => { finish = resolve; }));
        vi.stubGlobal("fetch", fetch);
        const filter = await import("app/filter-builder");
        const style = await import("app/style-builder");
        const open = {filter: () => filter.openFilterBuilder(""), style: () => style.openStyleBuilder("")};
        const other = first === "filter" ? "style" : "filter";
        const opening = open[first]();
        const simultaneous = open[other]();
        expect(fetch).toHaveBeenCalledTimes(1);
        expect(fetch.mock.calls[0][0]).toBe("/ui/media/condition-catalog");
        expect(document.getElementById(`${first}-builder-status`).textContent).toContain("Loading catalog");
        const catalog = [{group: "file", label: "File", fields: [{field: "filename", label: "Filename", operators: ["eq"]}]}];
        finish(response({ok: true, data: catalog}));
        await Promise.all([opening, simultaneous]);
        expect(document.querySelector("#filter-builder-rows .condition-row")).not.toBeNull();
        expect(document.querySelector(".style-builder-row")).not.toBeNull();
        expect(window.appState.filterBuilderCatalog).toBe(window.appState.styleBuilderCatalog);
        await filter.closeFilterBuilder();
        await style.closeStyleBuilder();
        await open[first]();
        await open[other]();
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it.each(["filter", "style"])("offers the recorded values of the run in view each time the %s builder opens", async (builder) => {
        const header = (fields) => `<aside class="task-result-context" data-task-result-fields='${JSON.stringify({group: "task_result", label: "Task run values", fields})}'></aside>`;
        document.body.innerHTML = modal(builder) + header([{field: "deviation_pct", label: "Size Deviation %", type: "decimal", operators: ["gt"]}]);
        Object.assign(window.appState, {filterPresets: [], stylePresets: [], filterBuilderCatalog: [], styleBuilderCatalog: [], activeStylePresetIds: []});
        const catalog = [{group: "file", label: "File", fields: [{field: "filename", label: "Filename", operators: ["eq"]}]}];
        const fetch = vi.fn().mockResolvedValue(response({ok: true, data: catalog}));
        vi.stubGlobal("fetch", fetch);
        const module = await import(`../../web/assets/js/app/${builder}-builder.js`);
        const open = () => builder === "filter" ? module.openFilterBuilder("") : module.openStyleBuilder("");
        const close = () => builder === "filter" ? module.closeFilterBuilder() : module.closeStyleBuilder();
        const groups = () => window.appState[`${builder}BuilderCatalog`].map((group) => group.group);

        await open();
        expect(groups()).toEqual(["file", "task_result"]);
        expect(window.appState[`${builder}BuilderCatalog`][1].fields[0].key).toBe("task_result.deviation_pct");
        await close();

        document.querySelector(".task-result-context").remove();
        await open();
        expect(groups()).toEqual(["file"]);
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it.each(["filter", "style"])("shows a %s fetch error and retries on its next open", async (builder) => {
        document.body.innerHTML = modal(builder);
        Object.assign(window.appState, {filterPresets: [], stylePresets: [], filterBuilderCatalog: [], styleBuilderCatalog: [], activeStylePresetIds: []});
        const fetch = vi.fn().mockResolvedValueOnce(response({ok: false}, false))
            .mockResolvedValueOnce(response({ok: true, data: []}));
        vi.stubGlobal("fetch", fetch);
        const module = await import(`../../web/assets/js/app/${builder}-builder.js`);
        const open = () => builder === "filter" ? module.openFilterBuilder("") : module.openStyleBuilder("");
        const close = () => builder === "filter" ? module.closeFilterBuilder() : module.closeStyleBuilder();
        await open();
        expect(document.getElementById(`${builder}-builder-status`).textContent).toContain("Could not load the catalog");
        expect(document.getElementById(`${builder}-builder-save-btn`).disabled).toBe(true);
        await close();
        await open();
        expect(document.querySelector(builder === "filter" ? "#filter-builder-rows .condition-row" : ".style-builder-row")).not.toBeNull();
        expect(fetch).toHaveBeenCalledTimes(2);
    });
});
