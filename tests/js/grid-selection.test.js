/**
 * Tests for grid-selection.js, the canvas grid's half of row selection.
 *
 * The grid here is a stand-in with the surface the module uses: the real row store, the
 * events, the held rows by index and a page fetch. The selection model and app/row-focus are
 * the real ones, so a click is asserted on the model it changes and the check state the
 * store reads back.
 *
 * Mirrors: web/assets/js/app/grid-selection.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/media-grid", () => ({
    onMediaGrid: vi.fn(),
    rowFocusKey: (/** @type {any} */ row) => row.kind === "folder" ? "path:" + String(row.id) : String(row.id),
}));
vi.mock("app/panel-layout", () => ({updatePanelLayout: vi.fn()}));
vi.mock("app/task-picker", () => ({setActionsStatus: vi.fn()}));
vi.mock("app/presets", () => ({collectFilterParams: () => new URLSearchParams("view=flat&sort=filename")}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));

const {appState} = await import("app/state");
const {GridStore} = await import("../../web/assets/js/app/grid-store.js");
const {bindGridSelection, resetGridSelectionForTests} = await import("../../web/assets/js/app/grid-selection.js");
const {clearAll, getSelectionPayload, getSelectionView, setSelectionView, syncMasterCheckbox} = await import("app/selection-model");
const {clearRowFocus, focusRowKey, getFocusedKey} = await import("app/row-focus");
const {requestJson} = await import("app/json-request");
const {setActionsStatus} = await import("app/task-picker");

/**
 * @typedef {{id: number | string, kind: "file" | "folder", attrs: Record<string, unknown>, cells: string[]}} Row
 */

/**
 * A grid of the given rows, holding only the pages listed, ten rows a page. With `hidden`, the
 * first folder is collapsed and that many server rows after it are not shown, so a shown
 * index and a server index differ past it.
 *
 * @param {Row[]} rows
 * @param {{view?: string, held?: number[], hidden?: number}} [options]
 */
function fakeGrid(rows, {view = "flat", held, hidden = 0} = {}) {
    const size = 10;
    const heldPages = new Set(held ?? Array.from({length: Math.ceil(rows.length / size)}, (_, i) => i + 1));
    const rowMap = {
        toServer: (/** @type {number} */ index) => index === 0 ? 0 : index + hidden,
        toView: (/** @type {number} */ server) => server === 0 ? 0 : server <= hidden ? -1 : server - hidden,
    };
    /** @type {Map<string, Array<(event: any) => void>>} */
    const handlers = new Map();
    /** @type {Array<(rows: Row[]) => void>} */
    const rowHandlers = [];
    const controller = new AbortController();
    const rowAt = (/** @type {number} */ index) => {
        const server = rowMap.toServer(index);
        return heldPages.has(Math.floor(server / size) + 1) ? rows[server] ?? null : null;
    };
    const grid = {
        store: new GridStore(() => {}),
        shell: Object.assign(document.createElement("div"), {}),
        checkboxesShown: true,
        totalRows: rows.length,
        rowCount: rows.length - hidden,
        rowMap,
        pageSize: size,
        signal: controller.signal,
        destroy: () => controller.abort(),
        on: (/** @type {string} */ type, /** @type {(event: any) => void} */ handler) => {
            handlers.set(type, [...(handlers.get(type) || []), handler]);
        },
        onRows: (/** @type {(rows: Row[]) => void} */ handler) => rowHandlers.push(handler),
        rowAt,
        indexOfId: (/** @type {number | string} */ id) => {
            const server = rows.findIndex((row) => String(row.id) === String(id));
            const index = server < 0 ? -1 : rowMap.toView(server);
            return index >= 0 && rowAt(index) !== null ? index : -1;
        },
        *heldRows() {
            for (let index = 0; index < rows.length; index++) {
                if (rowAt(index) !== null) {
                    yield rows[index];
                }
            }
        },
        allRows: () => rows.every((_, index) => rowAt(index) !== null) ? rows : null,
        fetchPage: vi.fn((/** @type {number} */ page) => Promise.resolve({rows: rows.slice((page - 1) * size, page * size)})),
        hold: (/** @type {number} */ page) => {
            heldPages.add(page);
            rowHandlers.forEach((handler) => handler(rows.slice((page - 1) * size, page * size)));
        },
        /**
         * Clicks a row, as the grid's hit test reports it. With `taken`, a feature that bound
         * earlier, such as the status lane's chip, has already taken the click.
         *
         * @param {number} index
         * @param {{column?: string, shift?: boolean, ctrl?: boolean, meta?: boolean, act?: object, detail?: number, taken?: boolean}} [options]
         */
        click(index, {column = "file.filename", shift = false, ctrl = false, meta = false, act = null, detail = 1, taken = false} = {}) {
            let prevented = taken;
            const event = {
                type: "click", index, row: rowAt(index), columnKey: column, act,
                event: {shiftKey: shift, ctrlKey: ctrl, metaKey: meta, detail},
                get defaultPrevented() {
                    return prevented;
                },
                preventDefault() {
                    prevented = true;
                },
            };
            (handlers.get("click") || []).forEach((handler) => handler(event));
            return prevented;
        },
    };
    grid.shell.dataset.view = view;
    bindGridSelection(/** @type {any} */ (grid));
    return grid;
}

/**
 * @param {number} count
 * @param {(index: number) => Row} [make]
 * @returns {Row[]}
 */
function fileRows(count, make) {
    return Array.from({length: count}, (_, index) => make ? make(index) : {
        id: 100 + index, kind: "file", attrs: {file_path: "/media/f" + index + ".mkv", filter_match: index % 2 === 0}, cells: [],
    });
}

/**
 * The folder view: a folder row, then its three files, for each name.
 *
 * @param {string[]} [names]
 * @returns {Row[]}
 */
function folderRows(names = ["a", "b", "c"]) {
    /** @type {Row[]} */
    const rows = [];
    for (const name of names) {
        rows.push({id: "/media/" + name, kind: "folder", attrs: {path: "/media/" + name}, cells: []});
        for (let i = 0; i < 3; i++) {
            rows.push({id: rows.length + 500, kind: "file", attrs: {file_path: "/media/" + name + "/" + i + ".mkv"}, cells: []});
        }
    }
    return rows;
}

const selected = () => [...appState.selectedRowIds].map(Number).sort((a, b) => a - b);
const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

beforeEach(() => {
    clearAll();
    clearRowFocus();
    resetGridSelectionForTests();
    appState.selectMode = false;
    appState.lastCheckedRowId = null;
    appState.activeDetailRowId = null;
    document.body.innerHTML = "<input type=\"checkbox\" id=\"select-all-cb\">";
    vi.mocked(requestJson).mockReset();
    vi.mocked(setActionsStatus).mockReset();
});

afterEach(() => {
    setSelectionView(null);
});

describe("the checkbox lane", () => {
    it("checks and unchecks a file, and the store reads it back", () => {
        const grid = fakeGrid(fileRows(10));
        expect(grid.click(2, {column: "__select"})).toBe(true);
        expect(selected()).toEqual([102]);
        expect(grid.store.checkState(grid.rowAt(2))).toBe("checked");
        expect(getFocusedKey()).toBe("102");

        grid.click(2, {column: "__select"});
        expect(selected()).toEqual([]);
        expect(grid.store.checkState(grid.rowAt(2))).toBe("unchecked");
        expect(getFocusedKey()).toBe("");
    });

    it("checks a range with Shift from the last checked box", () => {
        const grid = fakeGrid(fileRows(10));
        grid.click(1, {column: "__select"});
        grid.click(4, {column: "__select", shift: true});
        expect(selected()).toEqual([101, 102, 103, 104]);
    });

    it("leaves a click on a hidden lane to the row, which a plain click focuses", () => {
        const grid = fakeGrid(fileRows(10));
        grid.checkboxesShown = false;
        expect(grid.click(3, {column: "__select"})).toBe(false);
        expect(selected()).toEqual([]);
    });

    it("leaves a click another feature took, such as a task chip's, unchecked", () => {
        const grid = fakeGrid(fileRows(10));
        grid.click(2, {column: "__select", taken: true});
        expect(selected()).toEqual([]);
        expect(getFocusedKey()).toBe("");
    });
});

describe("clicks on a row", () => {
    it("clears the checked rows on a plain click and lets the grid open the row", () => {
        const grid = fakeGrid(fileRows(10));
        grid.click(1, {ctrl: true});
        expect(selected()).toEqual([101]);
        expect(grid.click(5)).toBe(false);
        expect(selected()).toEqual([]);
    });

    it("toggles with Ctrl and checks the focused row first while nothing is checked", () => {
        const grid = fakeGrid(fileRows(10));
        focusRowKey("103");
        grid.click(6, {ctrl: true});
        expect(selected()).toEqual([103, 106]);
        grid.click(6, {ctrl: true});
        expect(selected()).toEqual([103]);
    });

    describe("on a Mac", () => {
        beforeEach(() => {
            document.documentElement.dataset.commandKey = "Cmd";
        });
        afterEach(() => {
            delete document.documentElement.dataset.commandKey;
        });

        it("toggles with Cmd and checks the focused row first, as Ctrl does elsewhere", () => {
            const grid = fakeGrid(fileRows(10));
            focusRowKey("103");
            grid.click(6, {meta: true});
            expect(selected()).toEqual([103, 106]);
            grid.click(6, {meta: true});
            expect(selected()).toEqual([103]);
        });

        it("leaves a Ctrl+click to the row's menu, as a right-click, so it checks and opens nothing", () => {
            const grid = fakeGrid(fileRows(10));
            focusRowKey("103");
            grid.click(2, {meta: true});
            expect(grid.click(6, {ctrl: true})).toBe(true);
            expect(grid.click(4, {ctrl: true, column: "__select"})).toBe(true);
            expect(selected()).toEqual([102, 103]);
        });
    });

    it("toggles with the Windows key too, as it always has, where the command key is Ctrl", () => {
        const grid = fakeGrid(fileRows(10));
        grid.click(6, {meta: true});
        expect(selected()).toEqual([106]);
    });

    it("selects a range with Shift, and its first Shift click only sets the anchor", () => {
        const grid = fakeGrid(fileRows(10));
        expect(grid.click(7, {shift: true})).toBe(true);
        expect(selected()).toEqual([]);
        grid.click(4, {shift: true});
        expect(selected()).toEqual([104, 105, 106, 107]);
    });

    it("leaves a chip or a crumb to act, and selects nothing", () => {
        const grid = fakeGrid(fileRows(10));
        expect(grid.click(2, {ctrl: true, act: {href: "/media?x=1"}})).toBe(false);
        expect(selected()).toEqual([]);
    });

    it("toggles on a plain click in quick select mode and opens nothing", () => {
        const grid = fakeGrid(fileRows(10));
        appState.selectMode = true;
        expect(grid.click(2)).toBe(true);
        grid.click(3);
        expect(selected()).toEqual([102, 103]);
    });
});

describe("folders", () => {
    it("selects a folder as a unit with its held files, and shows its parent part", () => {
        const grid = fakeGrid(folderRows(), {view: "folder"});
        grid.click(4, {column: "__select"});
        expect(getSelectionPayload()).toEqual({files: [], folders: ["/media/b"]});
        expect(grid.store.checkState(grid.rowAt(4))).toBe("checked");
        expect(grid.store.checkState(grid.rowAt(5))).toBe("checked");

        // Unchecking one of its files leaves the folder partly selected.
        grid.click(5, {column: "__select"});
        expect(grid.store.checkState(grid.rowAt(4))).toBe("indeterminate");
        expect(getSelectionPayload().folders).toEqual([]);
    });

    it("checks the files of a selected folder as their block arrives", () => {
        const grid = fakeGrid(folderRows(), {view: "folder", held: [1]});
        grid.click(8, {column: "__select"});
        expect(appState.selectedRowIds.has(510)).toBe(false);
        grid.hold(2);
        expect(appState.selectedRowIds.has(510)).toBe(true);
        expect(appState.selectedFileIdToPath.get(510)).toBe("/media/c/1.mkv");
    });

    /**
     * A folder a filter hides some files of reads as partly checked once its shown files are
     * checked, which is as checked as it gets, so a click on its box clears them rather than
     * checking it again.
     */
    it("clears a folder the table does not show whole once every file of it the table shows is checked", () => {
        const grid = fakeGrid(folderRows(), {view: "folder"});
        appState.folderCoverage.set("/media/b", {whole: false, shown: new Map([[505, "/media/b/0.mkv"], [506, "/media/b/1.mkv"]])});
        grid.click(5, {column: "__select"});
        grid.click(6, {column: "__select"});
        expect(grid.store.checkState(grid.rowAt(4))).toBe("indeterminate");

        grid.click(4, {column: "__select"});
        expect(getSelectionPayload()).toEqual({files: [], folders: []});

        // With one shown file unchecked, the box checks the folder again.
        grid.click(5, {column: "__select"});
        grid.click(4, {column: "__select"});
        expect(getSelectionPayload().folders).toEqual(["/media/b"]);
    });

    it("selects folders and files alike in a Shift range", () => {
        const grid = fakeGrid(folderRows(), {view: "folder"});
        grid.click(2, {column: "__select"});
        grid.click(5, {shift: true});
        expect(getSelectionPayload().folders).toEqual(["/media/b"]);
        expect(selected()).toEqual(expect.arrayContaining([502, 503, 505]));
    });
});

describe("a range over rows the grid does not hold", () => {
    it("asks the server for the flat view's ids between the two files", async () => {
        const grid = fakeGrid(fileRows(40), {held: [1, 4]});
        vi.mocked(requestJson).mockResolvedValue({ok: true, status: 200, message: "", data: {ok: true, ids: [102, 120, 135], paths: ["/a", "/b", "/c"]}});
        grid.click(2, {column: "__select"});
        grid.click(35, {shift: true});
        await flush();
        expect(String(vi.mocked(requestJson).mock.calls[0][0])).toContain("from_id=102&to_id=135");
        expect(selected()).toEqual([102, 120, 135]);
        expect(appState.selectedFileIdToPath.get(120)).toBe("/b");
    });

    it("fetches the missing pages in the folder view", async () => {
        const rows = folderRows(["a", "b", "c", "d", "e", "f"]);
        const grid = fakeGrid(rows, {view: "folder", held: [1, 3]});
        grid.click(1, {column: "__select"});
        grid.click(23, {shift: true});
        await flush();
        expect(grid.fetchPage).toHaveBeenCalledWith(2);
        // Rows 1 to 23 hold the files of a, and b to f whole.
        expect(selected()).toEqual(rows.slice(1).filter((row) => row.kind === "file").map((row) => Number(row.id)));
        expect(getSelectionPayload().folders).toEqual(["/media/b", "/media/c", "/media/d", "/media/e", "/media/f"]);
    });

    it("maps shown rows past a collapsed folder to their server pages", async () => {
        const rows = folderRows(["a", "b", "c", "d", "e", "f"]);
        // Folder a is collapsed, so shown row 1 is folder b, server row 4, and shown row 17
        // is folder f, server row 20.
        const grid = fakeGrid(rows, {view: "folder", held: [1, 3], hidden: 3});
        grid.click(1, {column: "__select"});
        grid.click(17, {shift: true});
        await flush();
        expect(grid.fetchPage).toHaveBeenCalledWith(2);
        expect(grid.fetchPage).toHaveBeenCalledTimes(1);
        expect(getSelectionPayload().folders).toEqual(["/media/b", "/media/c", "/media/d", "/media/e", "/media/f"]);
        expect(appState.selectedRowIds.has(501)).toBe(false);
    });

    it("abandons a range a plain click replaces", async () => {
        const grid = fakeGrid(fileRows(40), {held: [1, 4]});
        /** @type {(value: any) => void} */
        let answer = () => {};
        vi.mocked(requestJson).mockImplementation(() => new Promise((done) => { answer = done; }));
        grid.click(2, {column: "__select"});
        grid.click(35, {shift: true});
        grid.click(5);
        answer({ok: true, status: 200, message: "", data: {ok: true, ids: [102, 120, 135], paths: null}});
        await flush();
        expect(selected()).toEqual([]);
    });
});

describe("the selection view", () => {
    it("derives the master checkbox from every row once the grid holds them all", () => {
        const grid = fakeGrid(fileRows(3));
        const master = /** @type {HTMLInputElement} */ (document.getElementById("select-all-cb"));
        grid.click(0, {column: "__select"});
        expect([master.checked, master.indeterminate]).toEqual([false, true]);
        grid.click(1, {column: "__select"});
        grid.click(2, {column: "__select"});
        expect([master.checked, master.indeterminate]).toEqual([true, false]);
    });

    it("says nothing is held for a table the grid holds part of", () => {
        fakeGrid(fileRows(30), {held: [1]});
        expect(getSelectionView()?.allRows()).toBeNull();
        expect(getSelectionView()?.totalRows()).toBe(30);
    });

    it("stops being the view when its grid goes, and leaves a newer grid's view alone", () => {
        const old = fakeGrid(fileRows(3));
        const view = getSelectionView();
        fakeGrid(fileRows(3));
        old.destroy();
        expect(getSelectionView()).not.toBe(view);
        expect(getSelectionView()).not.toBeNull();
        syncMasterCheckbox();
    });
});
