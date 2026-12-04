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

vi.mock("app/media-grid", () => ({
    getMediaGrid: () => grid,
    onMediaGrid: (/** @type {(grid: any) => void} */ bind) => {
        binders.push(bind);
        return () => {};
    },
}));

const {installGridPending, pendRemoval, pendRename, resetGridPendingForTests, settleRows, settleRun} = await import("app/grid-pending");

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
        reloads: 0,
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
        reload() {
            fake.reloads += 1;
        },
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
        expect(grid.reloads).toBe(1);
        grid.arrive([file(1, "/m/A/a.mkv"), file(6, "/m/A/f.mkv")]);

        expect(grid.pending.has("1")).toBe(false);
        expect(grid.pending.has("6")).toBe(false);
        expect(grid.pending.has("3")).toBe(true);
        settleRun(41);
        expect(grid.reloads).toBe(1);
    });

    it("settles a run's marks on a list grid by listing their rows again rather than reloading", () => {
        grid.listMode = true;
        pendRemoval(41, [3], ["/m/A"]);
        settleRun(41);
        expect(grid.reloads).toBe(0);
        expect(grid.refreshed).toHaveLength(1);
        expect(grid.refreshed[0].sort()).toEqual(["/m/A", "/m/A/Season 1", "1", "2", "3"].sort());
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
        expect(grid.reloads).toBe(1);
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
