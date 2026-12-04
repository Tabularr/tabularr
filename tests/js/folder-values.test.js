/**
 * Folder view's folders: their order by a column with its chip, and what the files of each share on
 * its row.
 *
 * Mirrors: web/assets/js/app/folder-sort.js, folder-values.js, media-grid.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const refreshMediaTable = vi.fn();
vi.mock("app/filters", () => ({refreshMediaTable}));
vi.mock("app/presets", () => ({collectFilterParams: () => new URLSearchParams()}));
vi.mock("app/detail-panel", () => ({openDetailForFile: vi.fn()}));
vi.mock("app/tree-view", () => ({navigateToFolderPath: vi.fn()}));
vi.mock("app/temp-filter", () => ({applyTempFilterFromUrl: vi.fn(() => false)}));
/** @type {Array<{url: string, form: any, settle: (result: any) => void}>} */
let requests = [];
vi.mock("app/json-request", () => ({
    requestJson: (url, options) => new Promise((settle) => {
        requests.push({url, form: options.form, settle});
        options.signal?.addEventListener("abort", () => settle({ok: false, message: ""}));
    }),
}));

const {installActionDelegation} = await import("app/actions");
const {folderSortDirection, sortFoldersBy, startFolderSort} = await import("app/folder-sort");
const {bindFolderValues, FOLDERS_MAX, REST_MS} = await import("app/folder-values");
const {fittedFolderName, FOLDER_NAME_MIN, MediaGrid} = await import("app/media-grid");
installActionDelegation();

const value = (id) => document.getElementById(id).value;

function page(view, {sort = "", dir = "asc", label = ""} = {}) {
    document.body.innerHTML = `<div id="media-table-wrapper"><div class="virtual-table-shell" data-view="${view}" data-folder-sort="${sort}" data-folder-dir="${dir}" data-folder-sort-label="${label}">
        <table><thead><tr><th data-column-key="file.filename"></th><th data-column-key="audio.format" data-folder-sort="1"></th><th data-column-key="file.file_path"></th></tr></thead></table></div></div>
        <input id="filter-folder-sort" value=""><input id="filter-folder-dir" value="asc">
        <div id="folder-sort-chip" hidden><span class="path-nav-folder-sort__arrow"></span><span class="path-nav-folder-sort__column"></span><button data-action="folder-sort.by-name"></button></div>`;
}
const header = (key) => document.querySelector(`th[data-column-key="${key}"]`);

beforeEach(() => {
    vi.useFakeTimers();
    vi.clearAllMocks();
    requests = [];
});
afterEach(() => vi.useRealTimers());

describe("the order of the folders", () => {
    it("follows a press on a header whose column folders have a value of", () => {
        page("folder");
        sortFoldersBy(header("audio.format"), "desc");
        expect([value("filter-folder-sort"), value("filter-folder-dir")]).toEqual(["audio.format", "desc"]);
    });

    it.each(["file.filename", "file.file_path"])("goes back to the names with %s", (key) => {
        page("folder");
        document.getElementById("filter-folder-sort").value = "audio.format";
        sortFoldersBy(header(key), "asc");
        expect(value("filter-folder-sort")).toBe("");
    });

    it.each(["flat", "tree", "posters"])("is left alone in %s view", (view) => {
        page(view);
        document.getElementById("filter-folder-sort").value = "audio.format";
        sortFoldersBy(header("file.filename"), "asc");
        expect(value("filter-folder-sort")).toBe("audio.format");
        expect(folderSortDirection(header("audio.format"), "desc", "asc")).toBe("desc");
    });

    it("takes the direction the files have first, and turns with them next", () => {
        page("folder");
        expect(folderSortDirection(header("audio.format"), "desc", "asc")).toBe("asc");
        expect(folderSortDirection(header("file.file_path"), "desc", "asc")).toBe("desc");
        document.getElementById("filter-folder-sort").value = "audio.format";
        expect(folderSortDirection(header("audio.format"), "desc", "asc")).toBe("desc");
    });

    it("shows its chip, whose button takes the folders back to their names", () => {
        page("folder", {sort: "audio.format", dir: "desc", label: "Audio Format"});
        startFolderSort();
        const chip = document.getElementById("folder-sort-chip");
        expect([value("filter-folder-sort"), value("filter-folder-dir"), chip.hidden]).toEqual(["audio.format", "desc", false]);
        expect(chip.textContent.replace(/\s+/g, " ").trim()).toBe("↓Audio Format");
        expect(chip.querySelector("button").getAttribute("aria-label")).toBe("Folders are sorted by Audio Format. Sort them by name");
        chip.querySelector("button").dispatchEvent(new MouseEvent("click", {bubbles: true}));
        expect(value("filter-folder-sort")).toBe("");
        expect(refreshMediaTable).toHaveBeenCalledWith("folderSort");
    });

    it("has no chip by name and in the other views", () => {
        page("folder");
        startFolderSort();
        expect(document.getElementById("folder-sort-chip").hidden).toBe(true);
        page("flat");
        document.getElementById("folder-sort-chip").hidden = false;
        startFolderSort();
        expect(document.getElementById("folder-sort-chip").hidden).toBe(true);
    });
});

describe("what a folder's files share", () => {
    const folder = (path) => ({id: path, kind: "folder", attrs: {path}, cells: [path, ""]});
    const file = (id, path) => ({id, kind: "file", attrs: {parent_path: path}, cells: ["x"]});

    function fakeGrid(rows, view = "folder", first = 0, count = rows.length) {
        const controller = new AbortController();
        const handlers = {rows: [], replace: [], settle: []};
        const shell = document.createElement("div");
        shell.dataset.view = view;
        return {
            shell, rows, first, count, handlers, controller, signal: controller.signal, params: new URLSearchParams("view=folder&folder_sort=audio.format"),
            folderValues: null, folderValuesChanged: vi.fn(),
            visibleRange() { return {first: this.first, count: this.count}; },
            rowAt(index) { return this.rows[index] ?? null; },
            onRows: (handler) => handlers.rows.push(handler),
            onReplace: (handler) => handlers.replace.push(handler),
            onSettle: (handler) => handlers.settle.push(handler),
        };
    }
    const asked = () => JSON.parse(requests.at(-1).form.folders);
    const answer = async (folders) => {
        requests.at(-1).settle({ok: true, data: {ok: true, data: {folders}}});
        await vi.advanceTimersByTimeAsync(0);
    };

    /** @param {any} grid @param {string} shown the wrapper's data-folder-values */
    const inWrapper = (grid, shown) => {
        const wrapper = document.createElement("section");
        wrapper.id = "media-table-wrapper";
        wrapper.dataset.folderValues = shown;
        wrapper.append(grid.shell);
        document.body.append(wrapper);
        return grid;
    };

    it("is never asked for while Show Folder Values is off, so folder rows show none", async () => {
        const grid = inWrapper(fakeGrid([folder("/a"), file(1, "/a"), folder("/b")]), "0");
        bindFolderValues(grid);
        grid.handlers.rows.forEach((handler) => handler([folder("/b"), file(9, "/b")]));
        grid.handlers.settle.forEach((handler) => handler());
        grid.shell.dispatchEvent(new Event("scroll"));
        await vi.advanceTimersByTimeAsync(REST_MS * 10);
        expect(requests).toHaveLength(0);
        expect(grid.folderValues).toBeNull();
    });

    it("is asked for while Show Folder Values is on", async () => {
        const grid = inWrapper(fakeGrid([folder("/a"), file(1, "/a")]), "1");
        bindFolderValues(grid);
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(asked()).toEqual(["/a"]);
    });

    it("is asked for the folders in view once scrolling rests, with the table's own parameters", async () => {
        const grid = fakeGrid([folder("/a"), file(1, "/a"), folder("/b"), file(2, "/b"), folder("/c")], "folder", 0, 4);
        bindFolderValues(grid);
        await vi.advanceTimersByTimeAsync(REST_MS - 1);
        expect(requests).toHaveLength(0);
        await vi.advanceTimersByTimeAsync(1);
        expect(requests[0].url).toBe("/ui/media/folder-values?view=folder&folder_sort=audio.format");
        expect(asked()).toEqual(["/a", "/b"]);

        await answer([{path: "/a", cells: {"audio.format": "AAC"}}]);
        expect(grid.folderValues.get("/a")).toEqual({"audio.format": "AAC"});
        expect(grid.folderValues.get("/b")).toEqual({});
        // The grid draws the folders again, and the table widens a fitted column to a folder's
        // value, such as a size wider than its files'.
        expect(grid.folderValuesChanged).toHaveBeenCalledTimes(1);
        expect(grid.folderValuesChanged).toHaveBeenCalledWith([grid.rows[0], grid.rows[2]]);
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(requests).toHaveLength(1);

        grid.first = 1;
        grid.handlers.settle.forEach((handler) => handler());
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(asked()).toEqual(["/c"]);
    });

    it("is asked again for a folder one of whose files changed, and shows the old value meanwhile", async () => {
        const grid = fakeGrid([folder("/a"), file(1, "/a"), folder("/b")]);
        bindFolderValues(grid);
        await vi.advanceTimersByTimeAsync(REST_MS);
        await answer([{path: "/a", cells: {"audio.format": "AAC"}}, {path: "/b", cells: {"audio.format": "DTS"}}]);

        grid.handlers.replace.forEach((handler) => handler(file(1, "/a")));
        expect(grid.folderValues.get("/a")).toEqual({"audio.format": "AAC"});
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(asked()).toEqual(["/a"]);
        await answer([]);
        expect(grid.folderValues.get("/a")).toEqual({});

        grid.handlers.rows.forEach((handler) => handler([folder("/b"), file(9, "/b")]));
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(asked()).toEqual(["/b"]);
    });

    it("is asked again for a folder that changed while its first request was out", async () => {
        const grid = fakeGrid([folder("/a")]);
        bindFolderValues(grid);
        await vi.advanceTimersByTimeAsync(REST_MS);
        grid.handlers.rows.forEach((handler) => handler([file(1, "/a")]));
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(requests).toHaveLength(1);
        await answer([{path: "/a", cells: {"audio.format": "AAC"}}]);
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(requests).toHaveLength(2);
        expect(asked()).toEqual(["/a"]);
    });

    it("is asked again after an answer that did not come, with the next change", async () => {
        const grid = fakeGrid([folder("/a")]);
        bindFolderValues(grid);
        await vi.advanceTimersByTimeAsync(REST_MS);
        requests[0].settle({ok: false, message: "busy"});
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(requests).toHaveLength(1);
        grid.handlers.settle.forEach((handler) => handler());
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(requests).toHaveLength(2);
        expect(asked()).toEqual(["/a"]);
    });

    it("waits for the end of a scroll, and needs no other sign of it", async () => {
        const grid = fakeGrid([folder("/a")]);
        bindFolderValues(grid);
        await vi.advanceTimersByTimeAsync(REST_MS - 20);
        grid.shell.dispatchEvent(new Event("scroll"));
        await vi.advanceTimersByTimeAsync(REST_MS - 20);
        expect(requests).toHaveLength(0);
        await vi.advanceTimersByTimeAsync(20);
        expect(requests).toHaveLength(1);
    });

    it("has one request out at a time, of a bounded number of folders", async () => {
        const grid = fakeGrid(Array.from({length: FOLDERS_MAX + 20}, (_, index) => folder("/" + index)));
        bindFolderValues(grid);
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(asked()).toHaveLength(FOLDERS_MAX);
        grid.handlers.settle.forEach((handler) => handler());
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(requests).toHaveLength(1);
        await answer([]);
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(asked()).toHaveLength(20);
    });

    it.each(["flat", "tree", "posters"])("is not shown in %s view", async (view) => {
        const grid = fakeGrid([folder("/a")], view);
        bindFolderValues(grid);
        await vi.advanceTimersByTimeAsync(REST_MS);
        expect(grid.folderValues).toBeNull();
        expect(requests).toHaveLength(0);
    });
});

describe("a folder's name", () => {
    const crumb = (text, extra = "path-crumb--clickable") => `<span class="path-crumb ${extra}" data-path="/${text}">${text}</span>`;
    const sep = "<span class=\"path-crumb path-sep\">/</span>";
    const cell = `<button class="folder-expand-btn"></button><span class="folder-name">${sep}${crumb("media")}${sep}${crumb("Shows")}${sep}${crumb("A Long Show (2010)")}${sep}${crumb("Season 01")}</span>`;
    const text = (html) => {
        const template = document.createElement("template");
        template.innerHTML = html;
        return template.content.textContent;
    };

    it("gives up its first folders and keeps its end", () => {
        expect(text(fittedFolderName(cell, (html) => text(html).length <= 40))).toBe("…/Shows/A Long Show (2010)/Season 01");
        expect(text(fittedFolderName(cell, (html) => text(html).length <= 30))).toBe("…/A Long Show (2010)/Season 01");
        expect(text(fittedFolderName(cell, (html) => text(html).length <= 12))).toBe("…/Season 01");
        expect(fittedFolderName(cell, (html) => text(html).length <= 12)).toContain("data-path=\"/Season 01\"");
    });

    it("gives up the end of its own name last", () => {
        expect(text(fittedFolderName(cell, (html) => text(html).length <= 9))).toBe("…/Season…");
        expect(text(fittedFolderName(cell, () => false))).toBe("…/S…");
        expect(fittedFolderName("<b>no name</b>", () => false)).toBe("<b>no name</b>");
    });

    it("shows a column's folder word on every folder row, whatever its files share", () => {
        const value = (values, words) => (key) => MediaGrid.prototype.folderValue.call({folderValues: values, folderWords: words}, {attrs: {path: "/a"}}, key);
        const words = new Map([["file.file_type", "Folder"]]);
        const shown = value(new Map([["/a", {"file.file_type": "MKV Video", "audio.format": "AAC"}]]), words);
        expect(shown("file.file_type")).toBe("Folder");
        expect(shown("audio.format")).toBe("AAC");
        expect(value(new Map(), words)("file.file_type")).toBe("Folder");
        expect(value(null, words)("file.file_type")).toBe("");
    });

    it("reads the folder word from the header and escapes it", () => {
        const table = document.createElement("table");
        table.innerHTML = "<thead><tr><th data-column-key=\"file.filename\"></th><th data-column-key=\"file.file_type\" data-folder-word=\"A &amp; B\"></th></tr></thead>";
        document.body.append(table);
        const grid = {table, headHeight: 0};
        MediaGrid.prototype.readColumns.call(grid);
        expect(grid.folderWords.get("file.file_type")).toBe("A &amp; B");
        expect(grid.folderWords.has("file.filename")).toBe(false);
    });

    it("stands in the first column, and in more where that is narrow", () => {
        const span = (widths, values = new Map()) => MediaGrid.prototype.folderSpan.call({
            folderValues: values, viewWidth: 2000, columns: [{key: "__select", width: 32}, ...widths.map((width, index) => ({key: "c" + index, width}))], folderCellX: () => 32,
        });
        expect([...span([300, 100]).keys]).toEqual(["c0"]);
        expect([...span([FOLDER_NAME_MIN - 1, 100, 100]).keys]).toEqual(["c0", "c1"]);
        expect(span([80, 90, 100, 110]).width).toBe(270);
        expect(span([300]).width).toBe(1968);
        expect(span([2400, 100]).width).toBe(1968);
        expect(span([300, 100], null)).toBeNull();
    });
});
