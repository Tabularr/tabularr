/**
 * Copy Rows as Text: the selected rows, or the highlighted row, as text with a tab between
 * cells and a first line naming the visible columns, for pasting into a spreadsheet.
 *
 * Each cell reads as it does on screen, its markup taken as text, and a cell that shows only
 * an icon reads as the icon's name. A selected folder gives its files and no line of its own.
 * Rows the canvas grid holds are read where they are. The rest come from
 * `POST /ui/media/rows/selection` as lines of text in the table's order, read on the server
 * by `App\Web\Presenters\GridCellText` with the same rules. The tree view's grid holds the
 * rows it lists, so there selected files are read in the order they show, and a selected
 * folder's files come from the server in the folder view's order. A selection past
 * `SELECTION_PATHS_MAX` files is refused whole, as Copy's Full Paths refuses it.
 */

import {copyText} from "app/clipboard";
import {formatCount} from "app/count-formatter";
import {requestJson} from "app/json-request";
import {getMediaGrid} from "app/media-grid";
import {collectFilterParams} from "app/presets";
import {getFocusedKey} from "app/row-focus";
import {getSelectionPayload, hasAnySelection, isPathWithin} from "app/selection-model";
import {SELECTION_PATHS_MAX} from "app/selection-paths";
import {registerShortcut} from "app/shortcuts";
import {appState} from "app/state";
import {TAG_CHIP_CLASS} from "app/tag-chip";
import {toast} from "app/toast";

/** The route that reads the selected files' lines in the table's order. */
const SELECTION_ROWS_URL = "/ui/media/rows/selection";

/**
 * @typedef {import("app/media-grid").MediaGrid} MediaGrid
 * @typedef {import("app/grid-blocks").GridRow} GridRow
 */

/** Registers the command, which has no key until one is bound on Settings → Keyboard. */
export function installCopyRows() {
    registerShortcut("table.copy-rows", "copy-rows", {run: () => {
        const grid = getMediaGrid();
        if (grid === null) {
            return false;
        }
        void copyRows(grid);
        return true;
    }});
}

/**
 * What the copy holds: the selection, else the highlighted row, a folder row standing for its
 * files. A select all is every file the table matches, which the server reads itself, since
 * the ids the select all fetched may be of another scope. Null when there is nothing.
 *
 * @returns {{files: number[], folders: string[], all_matching?: true} | null}
 */
function rowsToCopy() {
    if (appState.selectAllMatching) {
        return {files: [], folders: [], all_matching: true};
    }
    if (hasAnySelection()) {
        return getSelectionPayload();
    }
    const key = getFocusedKey();
    if (key === "") {
        return null;
    }
    return key.startsWith("path:") ? {files: [], folders: [key.slice(5)]} : {files: [Number(key)], folders: []};
}

/**
 * Copies the rows to the clipboard and says how many went.
 *
 * @param {MediaGrid} grid
 * @param {{files: number[], folders: string[]}} [rows] the rows a menu acts on, else the
 *   selection or the highlighted row
 * @returns {Promise<boolean>} whether the text reached the clipboard
 */
export async function copyRows(grid, rows) {
    const wanted = rows ?? rowsToCopy();
    if (wanted === null) {
        toast.info("Select the rows to copy first.");
        return false;
    }
    if (wanted.files.length > SELECTION_PATHS_MAX) {
        toast.warning(`A copy of rows takes at most ${formatCount(SELECTION_PATHS_MAX)} files, and ${formatCount(wanted.files.length)} are selected.`);
        return false;
    }
    // A tree view's folder may be closed, with no file rows in the page, so its files come
    // from the server in the folder view's order, by folder and then the sort.
    const keys = grid.columnKeys();
    const read = grid.listMode && wanted.folders.length === 0
        ? listedLines(grid, keys)
        : heldLines(grid, wanted, keys) ?? await fetchLines(wanted, grid.listMode ? "folder" : null, keys);
    if (typeof read === "string") {
        toast.error(read);
        return false;
    }
    if (read.length === 0) {
        toast.info("No file the table shows is in the selection.");
        return false;
    }
    const copied = await copyText([grid.columnHeaders().map(clean).join("\t"), ...read].join("\n"));
    if (copied) {
        toast.success(read.length === 1 ? "Copied 1 row as text." : `Copied ${formatCount(read.length)} rows as text.`);
    } else {
        toast.error("The rows could not be put on the clipboard.");
    }
    return copied;
}

/**
 * The rows' lines when the grid holds every one of them, in the table's order, else null. A
 * folder or a select all always asks the server, which knows every file they hold.
 *
 * @param {MediaGrid} grid
 * @param {{files: number[], folders: string[]}} wanted
 * @param {string[]} keys
 * @returns {string[] | null}
 */
function heldLines(grid, wanted, keys) {
    if (wanted.folders.length > 0 || appState.selectAllMatching) {
        return null;
    }
    /** @type {Array<[number, GridRow]>} */
    const found = [];
    for (const id of wanted.files) {
        const index = grid.indexOfId(id);
        const row = index >= 0 ? grid.rowAt(index) : null;
        if (row === null) {
            return null;
        }
        found.push([index, row]);
    }
    found.sort((left, right) => left[0] - right[0]);
    return rowLines(keys, found.map(([, row]) => row), (row, key) => grid.cellHtml(row, key));
}

/**
 * The lines of the selected file rows a list grid shows, such as the tree view's, in the order
 * it shows them, else of the highlighted file or the files shown under the highlighted folder.
 *
 * @param {MediaGrid} grid
 * @param {string[]} keys
 * @returns {string[]}
 */
function listedLines(grid, keys) {
    const selecting = hasAnySelection();
    const key = getFocusedKey();
    const folder = key.startsWith("path:") ? key.slice(5) : null;
    /** @type {GridRow[]} */
    const rows = [];
    for (let index = 0; index < grid.rowCount; index++) {
        const row = grid.rowAt(index);
        if (row === null || row.kind !== "file") {
            continue;
        }
        const wanted = selecting
            ? grid.store.checkState(row) === "checked"
            : folder === null ? String(row.id) === key : isPathWithin(String(row.attrs.file_path || ""), folder);
        if (wanted) {
            rows.push(row);
        }
    }
    return rowLines(keys, rows, (row, column) => grid.cellHtml(row, column));
}

/**
 * The files' lines from the server, in the table's order and the grid's columns, or what went
 * wrong. The server reads each cell as `cellText()` reads it.
 *
 * @param {{files: number[], folders: string[]}} wanted
 * @param {string | null} view the view whose order to read them in, else the table's own
 * @param {string[]} keys the grid's column keys
 * @returns {Promise<string[] | string>}
 */
async function fetchLines(wanted, view, keys) {
    const params = collectFilterParams();
    params.delete("page");
    if (view !== null) {
        params.set("view", view);
    }
    const response = await requestJson(SELECTION_ROWS_URL + "?" + params.toString(), {json: wanted});
    const data = response.data;
    if (!response.ok || !data?.ok || !Array.isArray(data.data?.lines)) {
        return String(data?.error || response.message || "The rows could not be read.");
    }
    /** @type {string[]} */
    const lines = data.data.lines;
    /** @type {string[]} */
    const served = Array.isArray(data.data.column_keys) ? data.data.column_keys : [];
    if (served.length === keys.length && served.every((key, index) => key === keys[index])) {
        return lines;
    }
    const positions = new Map(served.map((key, index) => [key, index]));
    const picks = keys.map((key) => positions.get(key));
    return lines.map((line) => {
        const cells = line.split("\t");
        return picks.map((index) => index === undefined ? "" : cells[index] ?? "").join("\t");
    });
}

/**
 * A line a row, a tab between its cells in the order of the keys.
 *
 * @param {string[]} keys
 * @param {GridRow[]} rows
 * @param {(row: GridRow, key: string) => string} cellOf
 * @returns {string[]}
 */
export function rowLines(keys, rows, cellOf) {
    const template = document.createElement("template");
    return rows.map((row) => keys.map((key) => cellText(template, cellOf(row, key))).join("\t"));
}

/**
 * A cell's text as it reads on screen. A Unicode icon is an icon like any other and adds
 * nothing beside text, and title tag chips read as a list joined by ", ". A cell that shows
 * only an icon reads as the name the icon carries for a screen reader, its title, or its
 * image's alternative text, else as its Unicode glyphs. The server's `GridCellText` reads a
 * cell the same way, and `selection-text.json` holds the two together.
 *
 * @param {HTMLTemplateElement} template
 * @param {string} html
 * @returns {string}
 */
export function cellText(template, html) {
    // A template's content is inert, so an image in the cell is not fetched.
    template.innerHTML = html;
    const content = template.content;
    let glyphs = "";
    for (const icon of content.querySelectorAll(".utf-icon")) {
        glyphs += icon.textContent || "";
        icon.remove();
    }
    content.querySelectorAll("." + TAG_CHIP_CLASS).forEach((chip, index) => {
        if (index > 0) {
            chip.before(", ");
        }
    });
    const text = clean(content.textContent || "");
    if (text !== "") {
        return text;
    }
    const named = content.querySelector("[aria-label], [data-tooltip], [title], img[alt]");
    const name = named === null ? "" : clean(named.getAttribute("aria-label") || named.getAttribute("data-tooltip") || named.getAttribute("title") || named.getAttribute("alt") || "");
    return name !== "" ? name : clean(glyphs);
}

/**
 * Text with every run of white space, tabs and line breaks included, read as one space, so a
 * cell never splits a line or a column.
 *
 * @param {string} text
 */
function clean(text) {
    return text.replace(/\s+/g, " ").trim();
}
