/**
 * Tests for the row menus on the canvas grid, where a right-click lands on a canvas rather
 * than a row: the grid's contextmenu event opens the menu of a copy of the row, which
 * app/grid-row-element builds with the attributes and cells the table's row partials write.
 *
 * The grid is a stand-in with the surface the two modules use and a real row store. The
 * selection model and app/row-focus are the real ones.
 *
 * Mirrors: web/assets/js/app/context-menus.js
 * Mirrors: web/assets/js/app/grid-row-element.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {any} */
let grid = null;
/** @type {Array<(grid: any) => void>} */
const binders = [];

vi.mock("app/media-grid", () => ({
    getMediaGrid: () => grid,
    onMediaGrid: (/** @type {(grid: any) => void} */ bind) => {
        binders.push(bind);
        return () => {};
    },
    rowFocusKey: (/** @type {any} */ row) => row.kind === "folder" ? "path:" + String(row.id) : String(row.id),
}));
vi.mock("app/clipboard", () => ({copyText: vi.fn(() => Promise.resolve(true))}));
vi.mock("app/task-picker", async (importOriginal) => ({
    ...(await importOriginal()),
    setActionsStatus: vi.fn(),
}));

const {GridStore} = await import("../../web/assets/js/app/grid-store.js");
const {gridFileRowElement, gridFolderRowElement, gridRowElement} = await import("app/grid-row-element");
const {dismissContextMenu, dismissCtxDialog, wireContextMenuEvents, wireCtxDialogHtmxEvents} = await import("app/context-menus");
const {clearAll} = await import("app/selection-model");
const {clearRowFocus, getFocusedKey} = await import("app/row-focus");
const {appState} = await import("app/state");
const {copyText} = await import("app/clipboard");
const {setActionsStatus} = await import("app/task-picker");

const COLUMNS = ["file.filename", "file.file_extension", "media.video_codec"];

/** @param {number} id @param {Record<string, unknown>} [attrs] */
function file(id, attrs = {}) {
    return {
        id,
        kind: "file",
        attrs: {
            title_id: 3, file_path: `/m/Show/Episode ${id}.mkv`, parent_path: "/m/Show", filename: `Episode ${id}.mkv`,
            file_category: "video", detail_url: `/media/${id}/detail`, missing: false, stale: false,
            read_only: false, not_writable: false, filter_match: null, ...attrs,
        },
        cells: [`<span>Episode ${id}.mkv</span>`, ".mkv", '<span class="style-deco" data-style-icon-only="true" title="HEVC"><i></i></span>'],
    };
}

const FOLDER = {
    id: "/m/Show",
    kind: "folder",
    attrs: {path: "/m/Show", label: "/m/Show", file_count: 2, missing: false, title_scope: true, read_only: false, not_writable: false},
    cells: ['<button class="folder-expand-btn"></button><span class="folder-name folder-name--fullpath">Show</span>'],
};

/** @param {any[]} rows */
function fakeGrid(rows) {
    /** @type {Map<string, Set<(detail: any) => void>>} */
    const handlers = new Map();
    return {
        store: new GridStore(() => {}),
        handlers,
        on(/** @type {string} */ type, /** @type {(detail: any) => void} */ handler) {
            const set = handlers.get(type) ?? new Set();
            set.add(handler);
            handlers.set(type, set);
            return () => set.delete(handler);
        },
        *heldRows() {
            yield* rows;
        },
        indexOfId: (/** @type {number | string} */ id) => rows.findIndex((row) => String(row.id) === String(id)),
        rowAt: (/** @type {number} */ index) => rows[index] ?? null,
        columnKeys: () => COLUMNS,
        cellHtml: (/** @type {any} */ row, /** @type {string} */ key) => row.kind === "folder" ? row.cells[0] : row.cells[COLUMNS.indexOf(key)] ?? "",
        pending: new Map(),
        setPending(/** @type {Array<[string, any]>} */ changes) {
            changes.forEach(([key, change]) => this.pending.set(String(key), change));
        },
    };
}

/**
 * Sends the grid a right-click on a row, as its canvas hands one on, and returns the native
 * event and whether a handler took the grid's event.
 *
 * @param {any} row
 * @param {string | null} columnKey
 */
function rightClick(row, columnKey) {
    const event = new MouseEvent("contextmenu", {bubbles: true, cancelable: true, clientX: 120, clientY: 80});
    let taken = false;
    const detail = {
        type: "contextmenu", index: 0, row, columnKey, act: null, part: null, event,
        preventDefault() {
            taken = true;
        },
    };
    grid.handlers.get("contextmenu")?.forEach((/** @type {(detail: any) => void} */ handler) => handler(detail));
    return {event, taken};
}

/** @returns {HTMLElement} */
const menu = () => /** @type {HTMLElement} */ (document.querySelector(".ctx-menu"));

beforeAll(() => {
    wireContextMenuEvents();
    wireCtxDialogHtmxEvents();
});

beforeEach(() => {
    document.body.innerHTML = '<div id="ctx-dialog-anchor"></div><div id="task-log-modal-anchor"></div><div id="media-table-wrapper"></div>';
    grid = fakeGrid([FOLDER, file(7), file(8)]);
    binders.forEach((bind) => bind(grid));
    clearAll();
    clearRowFocus();
});

afterEach(() => {
    dismissContextMenu();
    document.body.innerHTML = "";
    delete document.body.dataset.libraryReadOnly;
    delete (/** @type {any} */ (window).htmx);
    grid = null;
    vi.clearAllMocks();
});

describe("a copy of a grid row", () => {
    it("carries the file row's attributes and its task state", () => {
        grid.store.set(7, {lane: "failed", taskJobId: "12", taskLabel: "Fix Subtitles"});
        const row = gridRowElement(grid, file(7, {missing: true, filter_match: false, read_only: true}));

        expect(row.matches("tr.media-row")).toBe(true);
        expect({...row.dataset}).toEqual({
            rowId: "7", titleId: "3", filePath: "/m/Show/Episode 7.mkv", parentPath: "/m/Show",
            filename: "Episode 7.mkv", fileCategory: "video", detailUrl: "/media/7/detail", deleted: "1",
            filterMatch: "0", rowStatus: "failed", taskJobId: "12", taskLabel: "Fix Subtitles",
            readOnly: "1", notWritable: "0",
        });
        expect(row.cells.length).toBe(0);
    });

    it("carries the cells by column key when asked", () => {
        const row = gridRowElement(grid, file(7), {cells: true});

        expect([...row.cells].map((cell) => cell.dataset.columnKey)).toEqual(COLUMNS);
        expect(row.querySelector('[data-column-key="file.filename"]')?.textContent).toBe("Episode 7.mkv");
    });

    it("carries a folder row's path, title scope and name", () => {
        const row = gridRowElement(grid, FOLDER, {cells: true});

        expect(row.matches("tr.folder-row")).toBe(true);
        expect(row.dataset.path).toBe("/m/Show");
        expect(row.dataset.titleScope).toBe("1");
        expect(row.querySelector(".folder-name")?.textContent).toBe("Show");
    });

    it("is found by id or path only among the rows the grid holds", () => {
        expect(gridFileRowElement(8)?.dataset.filename).toBe("Episode 8.mkv");
        expect(gridFileRowElement(99)).toBeNull();
        expect(gridFileRowElement("/m/Show")).toBeNull();
        expect(gridFolderRowElement("/m/Show")?.dataset.path).toBe("/m/Show");
        grid = null;
        expect(gridFileRowElement(8)).toBeNull();
    });
});

describe("a right-click on the grid", () => {
    it("gives the focus back to the row after a dialog its menu opened closes", async () => {
        document.body.insertAdjacentHTML("beforeend", '<main tabindex="-1"><div class="media-grid-body">'
            + '<div class="media-grid-mirror" tabindex="0" role="grid"></div><canvas></canvas></div></main>');
        grid.canvas = document.querySelector("canvas");
        const mirror = /** @type {HTMLElement} */ (document.querySelector(".media-grid-mirror"));
        // The press of a right-click focuses the main area, which has a tabindex of -1.
        /** @type {HTMLElement} */ (document.querySelector("main")).focus();
        const anchor = /** @type {HTMLElement} */ (document.getElementById("ctx-dialog-anchor"));
        /** @type {any} */ (window).htmx = {
            // The answer arrives after the click, once the menu has closed.
            ajax: vi.fn(async () => {
                await new Promise((resolve) => setTimeout(resolve, 0));
                anchor.innerHTML = '<div class="modal-backdrop"><div class="modal-content" role="dialog" tabindex="-1">Delete</div></div>';
                anchor.dispatchEvent(new CustomEvent("htmx:afterSwap", {bubbles: true}));
                /** @type {HTMLElement} */ (anchor.querySelector(".modal-content")).focus();
            }),
        };

        rightClick(file(7), "file.filename");
        /** @type {HTMLElement} */ (menu().querySelector('[data-action="trash"]')).click();
        await new Promise((resolve) => setTimeout(resolve, 5));

        expect(/** @type {any} */ (window).htmx.ajax).toHaveBeenCalled();
        expect(document.activeElement?.closest("#ctx-dialog-anchor")).not.toBeNull();

        dismissCtxDialog();

        expect(document.activeElement).toBe(mirror);
        expect(getFocusedKey()).toBe("7");
    });

    it("opens the file's menu at the pointer and focuses its row", () => {
        const {event, taken} = rightClick(file(7), "file.filename");

        expect(taken).toBe(true);
        expect(event.defaultPrevented).toBe(true);
        expect(menu().style.left).toBe("120px");
        expect(menu().style.top).toBe("80px");
        expect(menu().querySelector(".menu-heading")?.textContent).toBe("Episode 7.mkv");
        expect(getFocusedKey()).toBe("7");
    });

    it("copies the clicked cell's value, an icon-only style as its title", () => {
        rightClick(file(7), "media.video_codec");

        const item = /** @type {HTMLElement} */ (menu().querySelector('[data-action="copy-cell-value"]'));
        expect(item.dataset.cellText).toBe("HEVC");
        item.click();
        expect(copyText).toHaveBeenCalledWith("HEVC");
    });

    it("offers no cell value from the select column", () => {
        rightClick(file(7), "__select");

        expect(menu().querySelector('[data-action="copy-cell-value"]')).toBeNull();
        expect(menu().querySelector(".menu-heading")?.textContent).toBe("Episode 7.mkv");
    });

    it("opens the folder's menu on a folder row", () => {
        rightClick(FOLDER, null);

        expect(menu().querySelector(".menu-heading")?.textContent).toContain("Show");
        expect(menu().querySelector('[data-action="folder-rename"], [data-action="rename"]')).not.toBeNull();
        expect(getFocusedKey()).toBe("path:/m/Show");
    });

    it("acts on the checked files when the row is one of them", () => {
        appState.selectedRowIds.add(7);
        appState.selectedRowIds.add(8);
        appState.selectedFileIdToPath.set(7, "/m/Show/Episode 7.mkv");
        appState.selectedFileIdToPath.set(8, "/m/Show/Episode 8.mkv");

        rightClick(file(8), "file.filename");

        expect(menu().querySelector(".menu-heading")?.textContent).toBe("2 files selected");
        expect(menu().querySelector('[data-action="bulk-rename"]')).not.toBeNull();
    });

    it("grays out a change to a read-only library's file with its reason", () => {
        grid = fakeGrid([file(7, {read_only: true})]);
        binders.forEach((bind) => bind(grid));

        rightClick(grid.rowAt(0), "file.filename");

        const trash = /** @type {HTMLElement} */ (menu().querySelector('[data-action="trash"]'));
        expect(trash.classList.contains("is-disabled")).toBe(true);
        expect(trash.getAttribute("data-tooltip")).toBe("This library is read only");
    });

    it("says a missing file has been deleted", () => {
        grid = fakeGrid([file(7, {missing: true})]);
        binders.forEach((bind) => bind(grid));

        rightClick(grid.rowAt(0), "file.filename");

        expect(menu().querySelector('[data-action="move"]')?.getAttribute("data-tooltip")).toBe("File has been deleted");
    });

    it("opens the task log of the run the row's lane names", () => {
        grid.store.set(7, {lane: "failed", taskJobId: "12"});
        /** @type {any} */ (window).htmx = {ajax: vi.fn()};

        rightClick(file(7), "file.filename");
        /** @type {HTMLElement} */ (menu().querySelector('[data-action="task-log"]')).click();

        expect(/** @type {any} */ (window).htmx.ajax).toHaveBeenCalledWith("GET", "/partials/task-log/12?media_file_id=7", {
            target: "#task-log-modal-anchor", swap: "innerHTML",
        });
    });

    it("copies the row as JSON with every column's text", async () => {
        rightClick(file(7), "file.filename");
        /** @type {HTMLElement} */ (menu().querySelector('[data-action="copy-row-json"]')).click();
        await Promise.resolve();

        expect(JSON.parse(String(vi.mocked(copyText).mock.calls[0][0]))).toEqual({
            id: 7, filename: "Episode 7.mkv", file_path: "/m/Show/Episode 7.mkv", title_id: 3,
            columns: {"file.filename": "Episode 7.mkv", "file.file_extension": ".mkv", "media.video_codec": "HEVC"},
        });
    });

    it("copies the paths of checked files the grid holds", async () => {
        appState.selectedRowIds.add(7);
        appState.selectedRowIds.add(8);
        appState.selectedFileIdToPath.set(7, "/m/Show/Episode 7.mkv");
        appState.selectedFileIdToPath.set(8, "/m/Show/Episode 8.mkv");

        rightClick(file(7), "file.filename");
        /** @type {HTMLElement} */ (menu().querySelector('[data-action="copy-paths"]')).click();
        await vi.waitFor(() => expect(setActionsStatus).toHaveBeenCalledWith("Copied 2 paths to clipboard.", "success"));

        expect(copyText).toHaveBeenCalledWith("/m/Show/Episode 7.mkv\n/m/Show/Episode 8.mkv");
    });
});

describe("a launch the canvas grid shows at once", () => {
    it("takes moved rows out and draws a renamed row under its new name", () => {
        document.body.dispatchEvent(new CustomEvent("ctx:pathMoved", {detail: {fileIds: [7], folderPaths: ["/m/Show"], jobId: 41, succeeded: 3}}));
        document.body.dispatchEvent(new CustomEvent("ctx:pathRenamed", {detail: {kind: "file", fileId: 8, newName: "New.mkv", jobId: 42}}));

        expect(grid.pending.get("7")).toEqual({remove: true});
        expect(grid.pending.get("/m/Show")).toEqual({remove: true});
        expect(grid.pending.get("8")).toEqual({name: "New.mkv"});
    });
});
