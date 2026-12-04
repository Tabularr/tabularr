/**
 * Tests for grid-mirror.js, the canvas grid's offscreen `role="grid"` for screen readers.
 *
 * The grid is a stand-in with the surface the mirror reads. The mirror is built again when
 * the test calls the grid's settle handlers, as the grid calls them once it stops drawing.
 *
 * Mirrors: web/assets/js/app/grid-mirror.js
 */

import {beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/media-grid", () => ({
    onMediaGrid: vi.fn(),
    rowFocusKey: (/** @type {any} */ row) => row.kind === "folder" ? "path:" + String(row.id) : String(row.id),
}));

const {bindGridMirror} = await import("../../web/assets/js/app/grid-mirror.js");
const {GridStore} = await import("../../web/assets/js/app/grid-store.js");
const {clearRowFocus, focusRowKey} = await import("app/row-focus");

/**
 * @typedef {{id: number | string, kind: "file" | "folder", attrs: Record<string, unknown>, cells: string[]}} Row
 */

/** @param {Row[]} rows */
function fakeGrid(rows) {
    document.body.innerHTML = "<div class=\"shell\"><div class=\"media-grid-body\"><canvas></canvas></div></div>";
    /** @type {Array<() => void>} */
    const settles = [];
    const controller = new AbortController();
    const grid = {
        shell: /** @type {HTMLElement} */ (document.querySelector(".shell")),
        canvas: /** @type {HTMLCanvasElement} */ (document.querySelector("canvas")),
        store: new GridStore(() => {}),
        signal: controller.signal,
        totalRows: 500,
        rowCount: 500,
        first: 0,
        destroy: () => controller.abort(),
        onSettle: (/** @type {() => void} */ handler) => settles.push(handler),
        settle: () => settles.forEach((handler) => handler()),
        columnKeys: () => ["file.filename", "file.size"],
        columnHeaders: () => ["Filename", "File Size"],
        cellHtml: (/** @type {Row} */ row, /** @type {string} */ key) => row.cells[key === "file.filename" ? 0 : 1] ?? "",
        folderSpan: () => /** @type {{keys: Set<string>} | null} */ (null),
        folderValue: (/** @type {Row} */ row, /** @type {string} */ key) => row.id === "/m/a" && key === "file.size" ? "<i></i>3 GB" : "",
        visibleRange: () => ({first: grid.first, count: 3}),
        rowAt: (/** @type {number} */ index) => rows[index] ?? null,
        indexOfId: (/** @type {number | string} */ id) => rows.findIndex((row) => String(row.id) === String(id)),
    };
    return grid;
}

/** @param {number} count @returns {Row[]} */
function files(count) {
    return Array.from({length: count}, (_, index) => ({
        id: 100 + index,
        kind: /** @type {"file"} */ ("file"),
        attrs: {},
        cells: ["<span class=\"cell-text\">Episode <b>" + index + "</b></span> <img src=\"/flag.svg\" alt=\"\">", "1.2 GB"],
    }));
}

beforeEach(() => {
    clearRowFocus();
});

describe("the mirror", () => {
    it("holds the header and the visible rows as text under the whole table's row count", () => {
        const grid = fakeGrid(files(20));
        const mirror = bindGridMirror(/** @type {any} */ (grid));
        expect(mirror.getAttribute("role")).toBe("grid");
        expect(mirror.getAttribute("aria-rowcount")).toBe("501");
        const rows = [...mirror.querySelectorAll("[role=row]")];
        expect(rows.map((row) => row.getAttribute("aria-rowindex"))).toEqual(["1", "2", "3", "4"]);
        expect([...rows[0].children].map((cell) => cell.textContent)).toEqual(["Filename", "File Size"]);
        expect([...rows[1].children].map((cell) => cell.textContent)).toEqual(["Episode 0", "1.2 GB"]);
        // The cell's markup is read as text and never enters the page.
        expect(mirror.querySelector("img")).toBeNull();
    });

    it("follows the scroll once the grid settles, and says which rows are selected", () => {
        const grid = fakeGrid(files(20));
        const mirror = bindGridMirror(/** @type {any} */ (grid));
        grid.first = 10;
        grid.store.setSelection((row) => row.id === 111 ? "checked" : "unchecked");
        grid.settle();
        const rows = [...mirror.querySelectorAll("[role=row][aria-selected]")];
        expect(rows.map((row) => row.getAttribute("aria-rowindex"))).toEqual(["12", "13", "14"]);
        expect(rows.map((row) => row.getAttribute("aria-selected"))).toEqual(["false", "true", "false"]);
    });

    it("names the focused row as the active descendant, wherever it is", () => {
        const grid = fakeGrid(files(20));
        const mirror = bindGridMirror(/** @type {any} */ (grid));
        focusRowKey("117");
        const active = mirror.getAttribute("aria-activedescendant");
        expect(active).not.toBeNull();
        expect(document.getElementById(String(active))?.getAttribute("aria-rowindex")).toBe("19");
        clearRowFocus();
        expect(mirror.hasAttribute("aria-activedescendant")).toBe(false);
    });

    it("reads what a folder's files share after its name", () => {
        const grid = fakeGrid([{id: "/m/a", kind: "folder", attrs: {}, cells: ["<span class=\"folder-name\">a</span>", "<b>2 files</b>"]}]);
        grid.folderSpan = () => ({keys: new Set(["file.filename"])});
        const mirror = bindGridMirror(/** @type {any} */ (grid));
        grid.settle();
        const cells = [...mirror.querySelectorAll("[role=row]")].at(-1)?.querySelectorAll("[role=gridcell]") ?? [];
        expect([...cells].map((cell) => [cell.textContent, cell.getAttribute("aria-colspan")])).toEqual([["a 2 files", "1"], ["3 GB", null]]);
    });

    it("spans a folder row's one cell across the columns", () => {
        const grid = fakeGrid([{id: "/m/a", kind: "folder", attrs: {}, cells: ["<span class=\"folder-name\">a</span>"]}, ...files(3)]);
        const mirror = bindGridMirror(/** @type {any} */ (grid));
        const cell = mirror.querySelector("[aria-rowindex=\"2\"] [role=gridcell]");
        expect(cell?.textContent).toBe("a");
        expect(cell?.getAttribute("aria-colspan")).toBe("2");
    });

    it("takes the focus from a click on the canvas and goes with its grid", () => {
        const grid = fakeGrid(files(5));
        const mirror = bindGridMirror(/** @type {any} */ (grid));
        grid.canvas.dispatchEvent(new MouseEvent("click"));
        expect(document.activeElement).toBe(mirror);
        grid.destroy();
        expect(mirror.isConnected).toBe(false);
        focusRowKey("101");
    });
});
