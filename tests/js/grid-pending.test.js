/**
 * Tests for grid-pending.js: a rename, a move or a trash marks the canvas grid's rows at once,
 * and the server settles the marks.
 *
 * The grid is a stand-in holding rows and recording what it is asked: the marks it is given,
 * the rows it fetches again and its reloads. app/media-grid's own tests cover how it draws a
 * mark.
 *
 * Mirrors: web/assets/js/app/grid-pending.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {any} */
let grid = null;
/** @type {Array<(grid: any) => void>} */
const binders = [];

const removeRows = vi.fn();
vi.mock("app/grid-removal", async (importOriginal) => ({...await importOriginal(), removeRows: (/** @type {any[]} */ ...args) => removeRows(...args)}));
vi.mock("app/media-grid", () => ({
    getMediaGrid: () => grid,
    onMediaGrid: (/** @type {(grid: any) => void} */ bind) => {
        binders.push(bind);
        return () => {};
    },
}));

const {holdUntilRunEnds, installGridPending, pendRemoval, pendRename, resetGridPendingForTests, runIsHeld, settleHeldRuns, settleRows, settleRun} = await import("app/grid-pending");
const {focusRowKey, getFocusedKey} = await import("app/row-focus");

/** What the last change took out: the files and the folders. */
const taken = () => ({files: [...removeRows.mock.calls.at(-1)?.[1].files].sort(), folders: [...removeRows.mock.calls.at(-1)?.[1].folders].sort()});

/** @param {number} id @param {string} path */
const file = (id, path) => ({id, kind: "file", attrs: {file_path: path}, cells: []});
/** @param {string} path */
const folder = (path) => ({id: path, kind: "folder", attrs: {path}, cells: []});

/** @param {any[]} rows */
function fakeGrid(rows) {
    /** @type {Set<(rows: any[]) => void>} */
    const rowHandlers = new Set();
    const fake = {
        rows,
        pending: new Map(),
        refreshed: /** @type {string[][]} */ ([]),
        *heldRows() {
            yield* fake.rows;
        },
        setPending(/** @type {Array<[string, any]>} */ changes) {
            for (const [key, change] of changes) {
                if (change) {
                    fake.pending.set(String(key), change);
                } else {
                    fake.pending.delete(String(key));
                }
            }
        },
        refreshRows(/** @type {string[]} */ ids) {
            fake.refreshed.push([...ids]);
        },
        /** @type {string | null} */
        focusedId: null,
        indexOfId: (/** @type {number | string} */ id) => fake.rows.findIndex((row) => String(row.id) === String(id)),
        rowAt: (/** @type {number} */ index) => fake.rows[index] ?? null,
        onRows(/** @type {(rows: any[]) => void} */ handler) {
            rowHandlers.add(handler);
            return () => rowHandlers.delete(handler);
        },
        arrive(/** @type {any[]} */ arrived) {
            rowHandlers.forEach((handler) => handler(arrived));
        },
    };
    return fake;
}

beforeEach(() => {
    vi.useFakeTimers();
    removeRows.mockClear();
    resetGridPendingForTests();
    installGridPending();
    grid = fakeGrid([folder("/m/A"), file(1, "/m/A/a.mkv"), folder("/m/A/Season 1"), file(2, "/m/A/Season 1/b.mkv"), file(3, "/m/B/c.mkv")]);
    binders.forEach((bind) => bind(grid));
});

afterEach(() => {
    vi.useRealTimers();
    grid = null;
});

describe("marking at launch", () => {
    it("takes moved files out at once", () => {
        pendRemoval(41, [3]);

        expect([...grid.pending]).toEqual([["3", {remove: true}]]);
    });

    it("takes a moved folder out with every held row under it, and rows that arrive under it later", () => {
        pendRemoval(41, [], ["/m/A/"]);

        expect([...grid.pending.keys()].sort()).toEqual(["/m/A", "/m/A/Season 1", "1", "2"]);

        grid.arrive([file(4, "/m/A/Season 1/d.mkv"), file(5, "/m/AB/e.mkv")]);
        expect(grid.pending.has("4")).toBe(true);
        expect(grid.pending.has("5")).toBe(false);
    });

    it("draws a renamed file or folder under its new name", () => {
        pendRename(42, 1, "new.mkv");
        pendRename(42, "/m/A", "Renamed");

        expect(grid.pending.get("1")).toEqual({name: "new.mkv"});
        expect(grid.pending.get("/m/A")).toEqual({name: "Renamed"});
    });

    it("marks nothing without a grid", () => {
        const held = grid;
        grid = null;
        pendRemoval(41, [3]);
        expect(held.pending.size).toBe(0);
    });
});

describe("settling", () => {
    it("ends a mark when a live update names the row and its fresh copy arrives", () => {
        pendRemoval(41, [3, 1]);

        settleRows([3, null, 99]);
        expect(grid.refreshed).toEqual([["3"]]);
        expect(grid.pending.has("3")).toBe(true);

        grid.arrive([file(3, "/m/B/c.mkv")]);
        expect(grid.pending.has("3")).toBe(false);
        expect(grid.pending.has("1")).toBe(true);
    });

    it("settles a run's marks at its end with one reload, and stops marking under its folders", () => {
        pendRemoval(41, [3], ["/m/A"]);

        settleRun(41);
        expect(removeRows).toHaveBeenCalledTimes(1);
        expect(taken()).toEqual({files: ["/m/A", "/m/A/Season 1", "1", "2", "3"], folders: ["/m/A"]});
        grid.arrive([file(1, "/m/A/a.mkv"), file(6, "/m/A/f.mkv")]);

        expect(grid.pending.has("1")).toBe(false);
        expect(grid.pending.has("6")).toBe(false);
        expect(grid.pending.has("3")).toBe(true);
        settleRun(41);
        expect(removeRows).toHaveBeenCalledTimes(1);
    });

    it("takes a moved file's row out at once and keeps its folder's row until the run ends", () => {
        holdUntilRunEnds(41, [2], ["/m/A/Season 1", "/m/C"]);
        expect([...grid.pending]).toEqual([["2", {remove: true}]]);
        expect(runIsHeld(41)).toBe(true);
        expect(removeRows).not.toHaveBeenCalled();

        settleRun(41);
        expect(taken()).toEqual({files: ["2"], folders: ["/m/A/Season 1", "/m/C"]});
        expect(runIsHeld(41)).toBe(false);
    });

    it("lists the folders of a run whose files the grid does not hold, such as a collapsed folder's", () => {
        holdUntilRunEnds(41, [], ["/m/Z"]);
        settleRun(41);
        expect(taken()).toEqual({files: [], folders: ["/m/Z"]});
    });

    it("ends the wait of every held run for a page that missed the end, and of no other", () => {
        holdUntilRunEnds(41, [2], ["/m/A/Season 1"]);
        pendRemoval(42, [3]);
        settleHeldRuns();
        expect(removeRows).toHaveBeenCalledTimes(1);
        expect(taken()).toEqual({files: ["2"], folders: ["/m/A/Season 1"]});
    });

    it("hands the focus of a row it takes out to the next row that stays", () => {
        grid.focusedId = "1";
        focusRowKey("1");
        pendRemoval(41, [1, 2]);
        expect(getFocusedKey()).toBe("path:/m/A/Season 1");
        focusRowKey("");
    });

    it("ends a settling mark no fresh copy ends, a row that left the view included", () => {
        pendRemoval(41, [3]);
        settleRun(41);

        vi.advanceTimersByTime(60000);

        expect(grid.pending.size).toBe(0);
    });

    it("settles a mark with no run to wait for after a while", () => {
        pendRename(0, 1, "new.mkv");

        vi.advanceTimersByTime(120000);
        expect(removeRows).toHaveBeenCalledTimes(1);
        grid.arrive([file(1, "/m/A/a.mkv")]);

        expect(grid.pending.size).toBe(0);
    });

    it("forgets the marks of the grid before when a new grid is built", () => {
        pendRemoval(41, [], ["/m/A"]);
        grid = fakeGrid([file(7, "/m/A/g.mkv")]);
        binders.forEach((bind) => bind(grid));

        grid.arrive([file(7, "/m/A/g.mkv")]);

        expect(grid.pending.size).toBe(0);
    });
});
