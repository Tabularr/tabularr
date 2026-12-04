/**
 * Files dragged in from the desktop over the canvas grid, which has no folder row elements:
 * the grid's hit test names the folder under the cursor, its row store carries the highlight,
 * and a copy of its row says whether the folder's library takes new files.
 *
 * The grid is a stand-in with the surface the module uses and a real row store.
 *
 * Mirrors: web/assets/js/app/drop-import.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {any} */
let grid = null;

vi.mock("app/media-grid", () => ({
    getMediaGrid: () => grid,
    onMediaGrid: () => () => {},
}));
vi.mock("app/toast", () => ({toast: {error: vi.fn(), success: vi.fn(), info: vi.fn()}}));
vi.mock("app/confirm", () => ({confirmAsk: vi.fn()}));
vi.mock("app/csrf", () => ({postJson: vi.fn(), csrfToken: () => "token"}));
vi.mock("app/filters", () => ({refreshMediaTable: vi.fn()}));

const {applyDropHighlight, clearDropHighlight, importPathsInto, resetDropImportForTests, resolveDropTarget} = await import("app/drop-import");
const {GridStore} = await import("../../web/assets/js/app/grid-store.js");
const {toast} = await import("app/toast");
const {postJson} = await import("app/csrf");

/** @param {string} path @param {Record<string, unknown>} [attrs] */
const folder = (path, attrs = {}) => ({id: path, kind: "folder", attrs: {path, ...attrs}, cells: [""]});
const file = {id: 7, kind: "file", attrs: {file_path: "F:/Media/Movies/a.mkv"}, cells: []};

/** A grid of 36 px rows: two folders, then a file. @param {any[]} rows */
function fakeGrid(rows) {
    const canvas = document.createElement("canvas");
    document.getElementById("media-table-wrapper")?.append(canvas);
    return {
        canvas,
        store: new GridStore(() => {}),
        hitAt: (/** @type {number} */ _x, /** @type {number} */ y) => {
            const row = rows[Math.floor(y / 36)];
            return row ? {index: Math.floor(y / 36), row, columnKey: null, part: null} : null;
        },
        *heldRows() {
            yield* rows;
        },
    };
}

beforeEach(() => {
    resetDropImportForTests();
    document.body.innerHTML = '<input id="path-nav-input" value="F:/Media"><div id="path-nav-input-wrap"></div><div id="media-table-wrapper"></div>';
    grid = fakeGrid([folder("F:/Media/Movies"), folder("F:/Media/Shows"), file]);
    document.elementFromPoint = () => grid.canvas;
});

afterEach(() => {
    grid = null;
    vi.clearAllMocks();
});

describe("a drop over the canvas grid", () => {
    it("targets the folder row under the cursor", () => {
        expect(resolveDropTarget(10, 36 + 5, document, {devicePixelRatio: 1}))
            .toEqual({kind: "folder", path: "F:/Media/Shows"});
    });

    it("falls back to the folder in view over a file row or below the rows", () => {
        expect(resolveDropTarget(10, 72 + 5, document, {devicePixelRatio: 1})).toEqual({kind: "current", path: "F:/Media"});
        expect(resolveDropTarget(10, 36 * 9, document, {devicePixelRatio: 1})).toEqual({kind: "current", path: "F:/Media"});
    });

    it("moves the highlight between the grid's folder rows and the path bar, and clears it", () => {
        applyDropHighlight(resolveDropTarget(10, 5, document, {devicePixelRatio: 1}));
        expect(grid.store.get("F:/Media/Movies").dropTarget).toBe(true);

        applyDropHighlight(resolveDropTarget(10, 36 + 5, document, {devicePixelRatio: 1}));
        expect(grid.store.get("F:/Media/Movies").dropTarget).toBeFalsy();
        expect(grid.store.get("F:/Media/Shows").dropTarget).toBe(true);

        applyDropHighlight(resolveDropTarget(10, 72 + 5, document, {devicePixelRatio: 1}));
        expect(grid.store.get("F:/Media/Shows").dropTarget).toBeFalsy();
        expect(document.getElementById("path-nav-input-wrap")?.classList.contains("is-drop-target")).toBe(true);

        applyDropHighlight(resolveDropTarget(10, 5, document, {devicePixelRatio: 1}));
        expect(document.getElementById("path-nav-input-wrap")?.classList.contains("is-drop-target")).toBe(false);
        clearDropHighlight();
        expect(grid.store.get("F:/Media/Movies").dropTarget).toBeFalsy();
    });

    it("refuses an import into a read-only library's folder the grid holds", async () => {
        grid = fakeGrid([folder("F:/Media/Movies", {read_only: true})]);

        await importPathsInto(["D:\\Downloads\\a.mkv"], "F:/Media/Movies");

        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining("This library is read only"));
        expect(postJson).not.toHaveBeenCalled();
    });
});
