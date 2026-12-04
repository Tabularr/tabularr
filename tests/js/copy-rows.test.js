/**
 * Tests for copy-rows.js, Copy Rows as Text.
 *
 * The cells come from the grid's contract fixture, which PHP renders, so a cell reads as text
 * the way the presenter writes it. The grid is a stand-in with the surface the module reads,
 * and the selection model and app/row-focus are the real ones.
 *
 * Mirrors: web/assets/js/app/copy-rows.js
 */

import {readFileSync} from "node:fs";
import {beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/clipboard", () => ({copyText: vi.fn(() => Promise.resolve(true))}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/presets", () => ({collectFilterParams: () => new URLSearchParams("view=folder&sort=filename&page=3")}));
vi.mock("app/toast", () => ({toast: {info: vi.fn(), success: vi.fn(), error: vi.fn(), warning: vi.fn()}}));
vi.mock("app/media-grid", () => ({getMediaGrid: vi.fn(() => null)}));

const {cellText, copyRows, rowLines} = await import("../../web/assets/js/app/copy-rows.js");
const {copyText} = await import("app/clipboard");
const {requestJson} = await import("app/json-request");
const {toast} = await import("app/toast");
const {appState} = await import("app/state");
const {clearAll, selectFile, selectFolder} = await import("app/selection-model");
const {clearRowFocus, focusRowKey} = await import("app/row-focus");

/** @type {Record<string, string>} */
const CELLS = JSON.parse(readFileSync("tests/Fixtures/MediaGrid/cells.json", "utf8"));

/**
 * The text the server reads, beside the cells it read it from, which
 * MediaGridSelectionTextContractTest writes.
 *
 * @type {{
 *     cells: Array<{html: string, text: string}>,
 *     views: Record<string, {keys: string[], rows: Array<{kind: string, cells: string[]}>, lines: string[]}>
 * }}
 */
const SERVED = JSON.parse(readFileSync("tests/Fixtures/MediaGrid/selection-text.json", "utf8"));

/** @param {string} html */
const read = (html) => cellText(document.createElement("template"), html);

/**
 * @typedef {{id: number | string, kind: "file" | "folder", attrs: Record<string, unknown>, cells: string[]}} Row
 */

/**
 * @param {Row[]} rows
 * @param {boolean} [listMode] whether it is a list grid, such as the tree view's
 */
function fakeGrid(rows, listMode = false) {
    return /** @type {any} */ ({
        listMode,
        rowCount: rows.length,
        store: {checkState: (/** @type {Row} */ row) => appState.selectedRowIds.has(Number(row.id)) ? "checked" : "unchecked"},
        columnHeaders: () => ["Filename", "Audio"],
        columnKeys: () => ["file.filename", "audio.codec"],
        cellHtml: (/** @type {Row} */ row, /** @type {string} */ key) => row.cells[key === "file.filename" ? 0 : 1] ?? "",
        indexOfId: (/** @type {number | string} */ id) => rows.findIndex((row) => String(row.id) === String(id)),
        rowAt: (/** @type {number} */ index) => rows[index] ?? null,
    });
}

/** @param {number} id @param {string} name @param {string} audio @returns {Row} */
const file = (id, name, audio) => ({id, kind: "file", attrs: {file_path: "/m/" + name}, cells: [name, audio]});

beforeEach(() => {
    clearAll();
    clearRowFocus();
    vi.mocked(copyText).mockClear();
    vi.mocked(requestJson).mockReset();
    Object.values(toast).forEach((fn) => vi.mocked(fn).mockClear());
});

describe("a cell's text", () => {
    it("reads the presenter's cells as they show on screen", () => {
        expect(read(CELLS["text.escaped"])).toBe("Tom & Jerry <Uncut> \"Pilot\"");
        expect(read(CELLS["text.multi"])).toBe("AAC | AC3 | DTS");
        expect(read(CELLS["filename.search"])).toBe("Winter Camp (2024).mkv");
        expect(read(CELLS["deco.icon_fa"])).toBe("HEVC");
    });

    it("reads an icon that stands alone as its name", () => {
        expect(read(CELLS["deco.icon_only"])).toBe("HEVC");
        expect(read(CELLS["filename.icon_only"])).toBe("Winter Camp (2024).mkv");
        expect(read("<img src=\"/assets/flags/x.svg\" alt=\"🇨🇳\">")).toBe("🇨🇳");
    });

    it("keeps a cell on one line and in one column", () => {
        expect(read("A\tB\nC  D")).toBe("A B C D");
        expect(rowLines(["a", "b"], [file(1, "x", "y")], (row, key) => key === "a" ? "One\ttwo" : "Three\nfour"))
            .toEqual(["One two\tThree four"]);
    });
});

describe("copying rows", () => {
    it("copies the selected held rows in the table's order with a line of column names", async () => {
        const grid = fakeGrid([file(10, "A.mkv", "AAC"), file(11, "B.mkv", CELLS["text.multi"]), file(12, "C.mkv", "Opus")]);
        selectFile(12, "/m/C.mkv");
        selectFile(10, "/m/A.mkv");

        expect(await copyRows(grid)).toBe(true);
        expect(copyText).toHaveBeenCalledWith("Filename\tAudio\nA.mkv\tAAC\nC.mkv\tOpus");
        expect(requestJson).not.toHaveBeenCalled();
        expect(toast.success).toHaveBeenCalledWith("Copied 2 rows as text.");
    });

    it("copies the highlighted row when nothing is selected, and asks for a selection when nothing is highlighted", async () => {
        const grid = fakeGrid([file(10, "A.mkv", "AAC")]);
        expect(await copyRows(grid)).toBe(false);
        expect(toast.info).toHaveBeenCalledWith("Select the rows to copy first.");

        focusRowKey("10");
        await copyRows(grid);
        expect(copyText).toHaveBeenCalledWith("Filename\tAudio\nA.mkv\tAAC");
    });

    it("reads a folder's files from the server in its order, by their column keys, and never a folder line", async () => {
        const grid = fakeGrid([{id: "/m/show", kind: "folder", attrs: {}, cells: ["show"]}]);
        selectFolder("/m/show");
        vi.mocked(requestJson).mockResolvedValue({ok: true, status: 200, message: "", data: {ok: true, data: {
            column_keys: ["audio.codec", "file.filename"],
            lines: ["AAC\tE01.mkv", "DTS\tE02.mkv"],
        }}});

        await copyRows(grid);
        const [url, options] = vi.mocked(requestJson).mock.calls[0];
        expect(String(url)).toBe("/ui/media/rows/selection?view=folder&sort=filename");
        expect(options).toEqual({json: {files: [], folders: ["/m/show"]}});
        expect(copyText).toHaveBeenCalledWith("Filename\tAudio\nE01.mkv\tAAC\nE02.mkv\tDTS");
    });

    it("copies the selected files a list grid shows, in its order, and never asks the server", async () => {
        const LISTED = "Filename\tAudio\nA1.mkv\tAAC\nA2.mkv\tDTS";
        const rows = [{id: "/m/a", kind: /** @type {"folder"} */ ("folder"), attrs: {}, cells: ["a"]}, file(30, "A1.mkv", "AAC"), file(31, "A2.mkv", "DTS")];
        const grid = fakeGrid(rows, true);
        selectFile(31, "/m/A2.mkv");
        selectFile(30, "/m/A1.mkv");
        await copyRows(grid);
        expect(copyText).toHaveBeenLastCalledWith(LISTED);

        expect(requestJson).not.toHaveBeenCalled();
    });

    it("reads a list grid's folder from the server in the folder view's order, since it may be closed", async () => {
        const grid = fakeGrid([{id: "/m/a", kind: /** @type {"folder"} */ ("folder"), attrs: {}, cells: ["a"]}], true);
        focusRowKey("path:/m/a");
        vi.mocked(requestJson).mockResolvedValue({ok: true, status: 200, message: "", data: {ok: true, data: {
            column_keys: ["file.filename", "audio.codec"],
            lines: ["A1.mkv\tAAC"],
        }}});
        await copyRows(grid);
        expect(String(vi.mocked(requestJson).mock.calls[0][0])).toBe("/ui/media/rows/selection?view=folder&sort=filename");
        expect(vi.mocked(requestJson).mock.calls[0][1]).toEqual({json: {files: [], folders: ["/m/a"]}});
        expect(copyText).toHaveBeenLastCalledWith("Filename\tAudio\nA1.mkv\tAAC");
    });

    it("asks the server for every matching file on a select all, whatever ids it fetched", async () => {
        const grid = fakeGrid([file(10, "A.mkv", "AAC")]);
        appState.selectAllMatching = true;
        vi.mocked(requestJson).mockResolvedValue({ok: true, status: 200, message: "", data: {ok: true, data: {
            column_keys: ["file.filename", "audio.codec"],
            lines: ["A.mkv\tAAC", "B.mkv\tDTS"],
        }}});
        await copyRows(grid);
        expect(vi.mocked(requestJson).mock.calls[0][1]).toEqual({json: {files: [], folders: [], all_matching: true}});
        expect(copyText).toHaveBeenLastCalledWith("Filename\tAudio\nA.mkv\tAAC\nB.mkv\tDTS");
    });

    it("says so when no file the table shows is in the selection", async () => {
        const grid = fakeGrid([]);
        selectFolder("/m/empty");
        vi.mocked(requestJson).mockResolvedValue({ok: true, status: 200, message: "", data: {ok: true, data: {column_keys: [], lines: []}}});
        expect(await copyRows(grid)).toBe(false);
        expect(toast.info).toHaveBeenCalledWith("No file the table shows is in the selection.");
        expect(copyText).not.toHaveBeenCalled();
    });

    it("asks the server for a held file whose row the grid does not hold", async () => {
        const grid = fakeGrid([file(10, "A.mkv", "AAC")]);
        selectFile(10, "/m/A.mkv");
        selectFile(99, "/m/Z.mkv");
        vi.mocked(requestJson).mockResolvedValue({ok: true, status: 200, message: "", data: {ok: true, data: {column_keys: [], lines: []}}});
        await copyRows(grid);
        expect(requestJson).toHaveBeenCalledTimes(1);
    });

    it("says what the server refused, and refuses more files than a copy takes before asking", async () => {
        const grid = fakeGrid([]);
        selectFolder("/m");
        vi.mocked(requestJson).mockResolvedValue({ok: false, status: 422, message: "Unprocessable", data: {ok: false, over_limit: true, error: "A copy of rows takes at most 10,000 files, and the selection holds 12,000."}});
        expect(await copyRows(grid)).toBe(false);
        expect(toast.error).toHaveBeenCalledWith("A copy of rows takes at most 10,000 files, and the selection holds 12,000.");
        expect(copyText).not.toHaveBeenCalled();

        clearAll();
        for (let id = 1; id <= 10001; id++) {
            appState.selectedRowIds.add(id);
        }
        vi.mocked(requestJson).mockClear();
        expect(await copyRows(grid)).toBe(false);
        expect(toast.warning).toHaveBeenCalledWith("A copy of rows takes at most 10,000 files, and 10,001 are selected.");
        expect(requestJson).not.toHaveBeenCalled();
    });
});

describe("the server's text against the browser's", () => {
    it.each(SERVED.cells.map(({html, text}) => [html, text]))("reads %j as the browser reads it", (html, text) => {
        expect(text).toBe(read(html));
    });

    it.each(Object.keys(SERVED.views))("copies the %s view as the browser read the cells the grid rows carried", async (name) => {
        const view = SERVED.views[name];
        const keys = [...view.keys].reverse();
        const files = view.rows.filter((row) => row.kind === "file");
        const browser = files.map((row) => keys.map((key) => read(row.cells[view.keys.indexOf(key)])).join("\t"));
        const headers = keys.map((key) => " " + key + " ");
        const grid = /** @type {any} */ ({...fakeGrid([]), columnHeaders: () => headers, columnKeys: () => keys});
        appState.selectAllMatching = true;
        vi.mocked(requestJson).mockResolvedValue({ok: true, status: 200, message: "", data: {ok: true, data: {column_keys: view.keys, lines: view.lines}}});

        await copyRows(grid);
        appState.selectAllMatching = false;

        expect(files.length).toBeGreaterThan(0);
        expect(copyText).toHaveBeenLastCalledWith([keys.join("\t"), ...browser].join("\n"));
    });
});
