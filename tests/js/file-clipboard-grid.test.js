/**
 * Copy Files on the canvas grid with nothing checked, which copies the focused row. The grid
 * draws its focus from app/row-focus's key, so no row in the page carries `is-focused`.
 *
 * Mirrors: web/assets/js/app/file-clipboard.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {any} */
let grid = null;

vi.mock("app/media-grid", () => ({
    getMediaGrid: () => grid,
    onMediaGrid: () => () => {},
}));

const {hasRowsToCopy, selectedEntries} = await import("app/file-clipboard");
const {clearRowFocus, focusRowKey} = await import("app/row-focus");
const {GridStore} = await import("../../web/assets/js/app/grid-store.js");

const ROWS = [
    {id: "/m/Show", kind: "folder", attrs: {path: "/m/Show"}, cells: [""]},
    {id: 7, kind: "file", attrs: {file_path: "/m/Show/a.mkv"}, cells: []},
];

beforeEach(() => {
    document.body.innerHTML = '<div id="media-table-wrapper"></div>';
    grid = {
        store: new GridStore(() => {}),
        *heldRows() {
            yield* ROWS;
        },
    };
});

afterEach(() => {
    clearRowFocus();
    grid = null;
});

describe("the focused row of the canvas grid", () => {
    it("is what a copy carries with nothing checked", async () => {
        expect(hasRowsToCopy()).toBe(false);

        focusRowKey("7");
        expect(hasRowsToCopy()).toBe(true);
        expect((await selectedEntries()).entries).toEqual([{path: "/m/Show/a.mkv", id: 7}]);

        focusRowKey("path:/m/Show");
        expect((await selectedEntries()).entries).toEqual([{path: "/m/Show", id: null}]);
    });

    it("carries nothing when the grid does not hold the focused row", () => {
        focusRowKey("99");

        expect(hasRowsToCopy()).toBe(false);
    });
});
