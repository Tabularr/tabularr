/**
 * Tests for grid-keys.js, the media table's keys on the canvas grid.
 *
 * The grid is a stand-in with the surface the module uses, ten rows a page, which holds only
 * the pages a test names and takes another when the test hands it over. The selection model,
 * app/row-focus and app/grid-selection are the real ones.
 *
 * Mirrors: web/assets/js/app/grid-keys.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/media-grid", () => ({
    onMediaGrid: vi.fn(),
    rowFocusKey: (/** @type {any} */ row) => row.kind === "folder" ? "path:" + String(row.id) : String(row.id),
}));
vi.mock("app/detail-panel", async () => {
    const {clearRowFocus} = await import("app/row-focus");
    // The real panel clears the focus when it opens a file that has no row element.
    return {openDetailForFile: vi.fn(() => clearRowFocus())};
});
vi.mock("app/tree-view", () => ({navigateToFolderPath: vi.fn()}));
vi.mock("app/panel-layout", () => ({updatePanelLayout: vi.fn()}));
vi.mock("app/task-picker", () => ({setActionsStatus: vi.fn()}));
vi.mock("app/presets", () => ({collectFilterParams: () => new URLSearchParams("view=flat")}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));

const {appState} = await import("app/state");
const {GridStore} = await import("../../web/assets/js/app/grid-store.js");
const {bindGridSelection, resetGridSelectionForTests} = await import("../../web/assets/js/app/grid-selection.js");
const keys = await import("../../web/assets/js/app/grid-keys.js");
const {clearAll, setSelectionView} = await import("app/selection-model");
const {clearRowFocus, focusRowKey, getFocusedKey} = await import("app/row-focus");
const {openDetailForFile} = await import("app/detail-panel");
const {navigateToFolderPath} = await import("app/tree-view");

/**
 * @typedef {{id: number | string, kind: "file" | "folder", attrs: Record<string, unknown>, cells: string[]}} Row
 */

/**
 * @param {Row[]} rows
 * @param {number[]} [held]
 */
function fakeGrid(rows, held) {
    const size = 10;
    const heldPages = new Set(held ?? Array.from({length: Math.ceil(rows.length / size)}, (_, i) => i + 1));
    /** @type {Set<() => void>} */
    const rowHandlers = new Set();
    const rowAt = (/** @type {number} */ index) => heldPages.has(Math.floor(index / size) + 1) ? rows[index] ?? null : null;
    const grid = {
        store: new GridStore(() => {}),
        shell: document.createElement("div"),
        canvas: document.createElement("canvas"),
        checkboxesShown: true,
        totalRows: rows.length,
        rowCount: rows.length,
        rowMap: {toServer: (/** @type {number} */ index) => index, toView: (/** @type {number} */ server) => server},
        pageSize: size,
        signal: new AbortController().signal,
        scrolledTo: /** @type {number[]} */ ([]),
        on: () => {},
        onRows: (/** @type {() => void} */ handler) => {
            rowHandlers.add(handler);
            return () => rowHandlers.delete(handler);
        },
        rowAt,
        indexOfId: (/** @type {number | string} */ id) => rows.findIndex((row, index) => rowAt(index) !== null && String(row.id) === String(id)),
        *heldRows() {},
        allRows: () => null,
        fetchPage: vi.fn(),
        perLine: 1,
        pageRows: () => 5,
        scrollToIndex(/** @type {number} */ index) {
            grid.scrolledTo.push(index);
        },
        rowRect: () => new DOMRect(0, 100, 500, 36),
        hold(/** @type {number} */ page) {
            heldPages.add(page);
            rowHandlers.forEach((handler) => handler());
        },
    };
    grid.shell.dataset.view = "flat";
    bindGridSelection(/** @type {any} */ (grid));
    return /** @type {any} */ (grid);
}

/** @param {number} count @returns {Row[]} */
const files = (count) => Array.from({length: count}, (_, index) => ({id: 100 + index, kind: "file", attrs: {file_path: "/m/" + index}, cells: []}));
const selected = () => [...appState.selectedRowIds].map(Number).sort((a, b) => a - b);
const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

beforeEach(() => {
    clearAll();
    clearRowFocus();
    resetGridSelectionForTests();
    keys.resetGridKeysForTests();
    appState.selectMode = false;
    appState.lastCheckedRowId = null;
    appState.activeDetailRowId = null;
    vi.mocked(openDetailForFile).mockClear();
});

afterEach(() => {
    vi.useRealTimers();
    setSelectionView(null);
});

describe("moving the focus", () => {
    it("lands on the first row from no focus and shows its details once the keys rest", async () => {
        vi.useFakeTimers();
        const grid = fakeGrid(files(30));
        expect(keys.moveBy(grid, 1, false)).toBe(true);
        await vi.advanceTimersByTimeAsync(0);
        expect(getFocusedKey()).toBe("100");
        expect(openDetailForFile).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(250);
        expect(openDetailForFile).toHaveBeenCalledWith(100);
        expect(getFocusedKey()).toBe("100");
    });

    it("moves by one and by a page, and stops at both ends", async () => {
        const grid = fakeGrid(files(30));
        focusRowKey("102");
        keys.moveBy(grid, 1, false);
        await flush();
        expect(getFocusedKey()).toBe("103");
        keys.moveBy(grid, keys.pageRows(grid), false);
        await flush();
        expect(getFocusedKey()).toBe("107");
        keys.moveToEdge(grid, "down", false);
        await flush();
        expect(getFocusedKey()).toBe("129");
        expect(keys.moveBy(grid, 1, false)).toBe(true);
        await flush();
        expect(getFocusedKey()).toBe("129");
        expect(grid.scrolledTo.at(-1)).toBe(29);
    });

    it("clears the checked rows on a plain move, and keeps them in quick select mode", async () => {
        const grid = fakeGrid(files(30));
        appState.selectedRowIds.add(105);
        focusRowKey("102");
        keys.moveBy(grid, 1, false);
        await flush();
        expect(selected()).toEqual([]);

        appState.selectMode = true;
        appState.selectedRowIds.add(105);
        keys.moveBy(grid, 1, false);
        await flush();
        expect(selected()).toEqual([105]);
    });

    it("scrolls to a row no held block has and lands once its block arrives", async () => {
        const grid = fakeGrid(files(40), [1]);
        focusRowKey("109");
        keys.moveBy(grid, 1, false);
        await flush();
        expect(getFocusedKey()).toBe("109");
        expect(grid.scrolledTo).toContain(10);

        // A second press while the row is on its way counts from the row it is going to, and
        // only the newest move lands.
        keys.moveBy(grid, 1, false);
        const focused = vi.fn();
        const {onFocusKeyChange} = await import("app/row-focus");
        const stop = onFocusKeyChange(focused);
        grid.hold(2);
        await flush();
        stop();
        expect(getFocusedKey()).toBe("111");
        expect(focused.mock.calls.map(([key]) => key)).toEqual(["111"]);
    });
});

describe("a move on its way", () => {
    it("gives up a move on its way once a click focuses another row", async () => {
        const grid = fakeGrid(files(40), [1]);
        focusRowKey("109");
        keys.moveBy(grid, 1, false);
        await flush();
        expect(keys.currentIndex(grid)).toBe(10);

        // The reader clicks row 103 while row 110's block is on its way.
        focusRowKey("103");
        expect(keys.currentIndex(grid)).toBe(3);
        grid.hold(2);
        await flush();
        expect(getFocusedKey()).toBe("103");
    });

    it("gives up a move on its way when its grid goes, so the next grid starts from its focus", async () => {
        const controller = new AbortController();
        const grid = fakeGrid(files(40), [1]);
        grid.signal = controller.signal;
        focusRowKey("109");
        keys.moveBy(grid, 1, false);
        await flush();
        controller.abort();
        await flush();

        const next = fakeGrid(files(40));
        expect(keys.currentIndex(next)).toBe(9);
    });
});

describe("extending the selection", () => {
    it("checks from the anchor with Shift, and shrinks the range moving back", async () => {
        const grid = fakeGrid(files(30));
        focusRowKey("103");
        keys.moveBy(grid, 1, true);
        await flush();
        keys.moveBy(grid, 1, true);
        await flush();
        expect(selected()).toEqual([103, 104, 105]);
        keys.moveBy(grid, -1, true);
        await flush();
        expect(selected()).toEqual([103, 104]);
        expect(getFocusedKey()).toBe("104");
    });
});

describe("acting on the focused row", () => {
    it("checks and unchecks the focused row with Space", () => {
        const grid = fakeGrid(files(30));
        expect(keys.toggleRow(grid)).toBe(false);
        focusRowKey("104");
        keys.toggleRow(grid);
        expect(selected()).toEqual([104]);
        keys.toggleRow(grid);
        expect(selected()).toEqual([]);
    });

    it("opens a folder and shows a file's details at once", () => {
        const rows = [{id: "/m/a", kind: /** @type {"folder"} */ ("folder"), attrs: {}, cells: []}, ...files(5)];
        const grid = fakeGrid(rows);
        focusRowKey("path:/m/a");
        expect(keys.openRow(grid)).toBe(true);
        expect(navigateToFolderPath).toHaveBeenCalledWith("/m/a");
        expect(keys.showDetails(grid)).toBe(false);
        focusRowKey("101");
        expect(keys.showDetails(grid)).toBe(true);
        expect(openDetailForFile).toHaveBeenCalledWith(101);
    });

    it("opens the row's menu through a contextmenu on the canvas", () => {
        const grid = fakeGrid(files(30));
        const menu = vi.fn();
        grid.canvas.addEventListener("contextmenu", menu);
        focusRowKey("104");
        expect(keys.openRowMenu(grid)).toBe(true);
        expect(menu).toHaveBeenCalledTimes(1);
        expect(menu.mock.calls[0][0].clientY).toBe(135);
    });
});

describe("the row a menu item's key acts on", () => {
    it("is the focused row while nothing is checked, as a copy of the table's row", () => {
        const grid = fakeGrid(files(10));
        expect(keys.menuRow(grid)).toBeNull();
        focusRowKey("104");

        const row = keys.menuRow(grid);

        expect(row?.matches("tr.media-row")).toBe(true);
        expect(row?.dataset.rowId).toBe("104");
        expect(row?.dataset.filePath).toBe("/m/4");
    });

    it("is a checked row when the focused row is not checked, so the item acts on the selection", () => {
        const rows = files(10);
        const grid = fakeGrid(rows);
        grid.heldRows = function* () {
            yield* rows;
        };
        focusRowKey("104");
        keys.toggleRow(grid);
        expect(keys.menuRow(grid)?.dataset.rowId).toBe("104");

        focusRowKey("106");
        expect(keys.menuRow(grid)?.dataset.rowId).toBe("104");
    });
});

describe("the Open key on a file", () => {
    it("opens the file as a double click does, from a copy of its row", async () => {
        const {setActionsStatus} = await import("app/task-picker");
        const rows = files(3);
        rows[1] = {...rows[1], attrs: {...rows[1].attrs, missing: true}};
        const grid = fakeGrid(rows);
        grid.columnKeys = () => [];
        focusRowKey("101");

        expect(keys.openRow(grid)).toBe(true);
        expect(setActionsStatus).toHaveBeenCalledWith("The file is no longer in its folder, so it cannot be opened.", "error");
    });
});
