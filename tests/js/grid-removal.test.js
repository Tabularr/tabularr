/**
 * Tests for grid-removal.js: the rows of files that went and of the folders they emptied leave
 * the grid with the reader's place kept, the focus handed on, and nothing taken from under the
 * person's hand.
 *
 * Mirrors: web/assets/js/app/grid-removal.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));

const {requestJson} = await import("app/json-request");
const {focusRowKey, getFocusedKey} = await import("app/row-focus");
const {installRowHand} = await import("app/row-focus");
const {foldersAndAbove, holdFocus, removeRows} = await import("../../web/assets/js/app/grid-removal.js");

/** @param {number} id @param {string} folder */
const file = (id, folder) => ({id, kind: "file", attrs: {parent_path: folder}, cells: []});
/** @param {string} path */
const folder = (path) => ({id: path, kind: "folder", attrs: {}, cells: []});

/** A Folder view grid of these rows, whose reload after a removal answers `block`. */
function fakeGrid(/** @type {any[]} */ rows, /** @type {any} */ block = null) {
    const index = (/** @type {number | string} */ id) => rows.findIndex((row) => String(row.id) === String(id));

    return /** @type {any} */ ({
        rows,
        listMode: false,
        signal: new AbortController().signal,
        shell: {dataset: {view: "folder"}},
        params: new URLSearchParams("view=folder&page=3&known_total_rows=9"),
        focusedId: null,
        indexOfId: index,
        serverIndexOfId: index,
        rowAt: (/** @type {number} */ at) => rows[at] ?? null,
        refreshList: vi.fn(),
        reloadAfterRemoval: vi.fn(() => Promise.resolve(block)),
    });
}

const rows = () => [folder("/m/A"), file(1, "/m/A"), file(2, "/m/A"), folder("/m/B"), file(3, "/m/B"), file(4, "/m/B"), folder("/m/C"), file(5, "/m/C")];

beforeEach(() => {
    vi.useFakeTimers();
    installRowHand();
    vi.mocked(requestJson).mockReset();
});

afterEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = "";
    focusRowKey("");
});

describe("foldersAndAbove()", () => {
    it("names each folder and every folder above it, with one spelling", () => {
        expect([...foldersAndAbove(["/m/A/Season 1/", "/m/A", "C:\\m\\B"])]).toEqual(["/m/A/Season 1", "/m/A", "/m", "C:/m/B", "C:/m", "C:"]);
    });
});

describe("removeRows()", () => {
    it("reloads a paged grid once, and has a list grid list the folders again", () => {
        const paged = fakeGrid(rows());
        removeRows(paged, {files: [1], folders: ["/m/A"]});
        expect(paged.reloadAfterRemoval).toHaveBeenCalledTimes(1);

        const list = fakeGrid(rows());
        list.listMode = true;
        removeRows(list, {files: [1], folders: ["/m/A"]});
        expect(list.refreshList).toHaveBeenCalledWith(["1"], ["/m/A"]);
        expect(list.reloadAfterRemoval).not.toHaveBeenCalled();
    });

    it("keeps the row of an open context menu in place, also for a change that only brought rows", () => {
        const grid = fakeGrid(rows());
        grid.focusedId = "5";
        document.body.innerHTML = "<div class=\"ctx-menu\"></div>";
        removeRows(grid, {files: [], folders: []});
        expect(grid.reloadAfterRemoval.mock.calls[0][0]).toMatchObject({anchor: "5"});
    });

    it("waits while rows are dragged, and takes what came meanwhile with it", () => {
        const grid = fakeGrid(rows());
        grid.listMode = true;
        document.dispatchEvent(new Event("dragstart"));
        removeRows(grid, {files: [1], folders: ["/m/A"]});
        removeRows(grid, {files: [3], folders: ["/m/B"]});
        vi.advanceTimersByTime(5000);
        expect(grid.refreshList).not.toHaveBeenCalled();

        document.dispatchEvent(new Event("dragend"));
        vi.advanceTimersByTime(200);
        expect(grid.refreshList).toHaveBeenCalledTimes(1);
        expect(grid.refreshList).toHaveBeenCalledWith(["1", "3"], ["/m/A", "/m/B"]);
    });

    it("waits for an open context menu only when its row may go", () => {
        document.body.innerHTML = "<div class=\"ctx-menu\"></div>";
        const other = fakeGrid(rows());
        other.focusedId = "5";
        removeRows(other, {files: [1], folders: ["/m/A"]});
        expect(other.reloadAfterRemoval).toHaveBeenCalledTimes(1);

        const own = fakeGrid(rows());
        own.focusedId = "/m/A";
        removeRows(own, {files: [1], folders: ["/m/A/Season 1"]});
        vi.advanceTimersByTime(1000);
        expect(own.reloadAfterRemoval).not.toHaveBeenCalled();
        document.body.innerHTML = "";
        vi.advanceTimersByTime(200);
        expect(own.reloadAfterRemoval).toHaveBeenCalledTimes(1);
    });

    it("does nothing for a grid that went meanwhile", () => {
        const controller = new AbortController();
        const grid = fakeGrid(rows());
        grid.signal = controller.signal;
        document.dispatchEvent(new Event("dragstart"));
        removeRows(grid, {folders: ["/m/A"]});
        controller.abort();
        document.dispatchEvent(new Event("drop"));
        vi.advanceTimersByTime(200);
        expect(grid.reloadAfterRemoval).not.toHaveBeenCalled();
    });

    it("hands the focus of a folder that went to the next row that stayed", async () => {
        const grid = fakeGrid(rows(), {page: 1, rows: [folder("/m/A"), file(1, "/m/A"), folder("/m/C"), file(5, "/m/C")]});
        grid.focusedId = "/m/B";
        focusRowKey("path:/m/B");
        removeRows(grid, {files: [3, 4], folders: ["/m/B"]});
        await vi.advanceTimersByTimeAsync(0);
        expect(getFocusedKey()).toBe("path:/m/C");
    });

    it("keeps the focus on a folder that stayed, and on a folder that the block before may hold", async () => {
        const staying = fakeGrid(rows(), {page: 1, rows: rows()});
        staying.focusedId = "/m/B";
        focusRowKey("path:/m/B");
        removeRows(staying, {files: [3], folders: ["/m/B"]});
        await vi.advanceTimersByTimeAsync(0);
        expect(getFocusedKey()).toBe("path:/m/B");

        const before = fakeGrid(rows(), {page: 4, rows: [folder("/m/C"), file(5, "/m/C")]});
        before.focusedId = "/m/B";
        removeRows(before, {files: [3], folders: ["/m/B"]});
        await vi.advanceTimersByTimeAsync(0);
        expect(getFocusedKey()).toBe("path:/m/B");
    });

    it("says where a row is from the list of Folder view's folders", async () => {
        const grid = fakeGrid(rows());
        removeRows(grid, {files: [1], folders: ["/m/A"]});
        const {locate} = grid.reloadAfterRemoval.mock.calls[0][0];
        vi.mocked(requestJson).mockResolvedValue(/** @type {any} */ ({ok: true, data: {data: {folders: [["/m/0", 40], ["/m/B", 2], ["/m/C", 1]], sort_pending: false}}}));
        // The first row's folder went, so the second says the place: two rows after its folder's row.
        expect(await locate([{row: grid.rows[1], server: 1}, {row: grid.rows[5], server: 5}])).toBe(43);
        expect(vi.mocked(requestJson).mock.calls[0][0]).toBe("/ui/media/folders?view=folder");
        expect(await locate([{row: grid.rows[0], server: 0}])).toBeNull();

        vi.mocked(requestJson).mockResolvedValue(/** @type {any} */ ({ok: true, data: {data: {folders: [], sort_pending: true}}}));
        expect(await locate([{row: grid.rows[5], server: 5}])).toBeNull();
    });

    it("has no list of folders to ask for in the other views", () => {
        const grid = fakeGrid(rows());
        grid.shell.dataset.view = "posters";
        removeRows(grid, {folders: ["/m/A"]});
        expect(grid.reloadAfterRemoval).toHaveBeenCalledWith({locate: undefined});
    });
});

describe("holdFocus()", () => {
    it("takes the nearest row before when nothing after the focused row stayed", () => {
        const grid = fakeGrid(rows());
        grid.focusedId = "/m/C";
        focusRowKey("path:/m/C");
        holdFocus(grid, new Set(["/m/C"]))((id) => ["3", "4"].includes(id));
        expect(getFocusedKey()).toBe("4");
    });

    it("leaves a focus the person moved since, and takes one that the closing media panel dropped", () => {
        const grid = fakeGrid(rows());
        grid.focusedId = "1";
        focusRowKey("1");
        const moved = holdFocus(grid, new Set(["1"]));
        const dropped = holdFocus(grid, new Set(["1"]));
        focusRowKey("5");
        moved((id) => id === "2");
        expect(getFocusedKey()).toBe("5");
        focusRowKey("");
        dropped((id) => id === "2");
        expect(getFocusedKey()).toBe("2");
    });

    it("does nothing for a focus on a row that does not go", () => {
        const grid = fakeGrid(rows());
        grid.focusedId = "5";
        focusRowKey("5");
        holdFocus(grid, new Set(["1"]))(() => false);
        expect(getFocusedKey()).toBe("5");
    });
});
