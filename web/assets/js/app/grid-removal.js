/**
 * Takes rows that left the library out of the grid: files that went, and the folders and the
 * titles' cards they emptied.
 *
 * Three things hold for every such change. The reader's place stays, however many rows went above
 * it. A focused row that went hands the focus to the next row, so the keys go on from there. And
 * no row goes under the person's hand: while a row is dragged, a range is being checked, or the
 * context menu of a row that is going stands open, the change waits until that ends.
 */

import {focusRowKey, getFocusedKey} from "app/row-focus";
import {handIsOnRows} from "app/row-hand";
import {toForwardSlashes} from "app/client-paths";
import {requestJson} from "app/json-request";

/**
 * @typedef {import("app/media-grid").MediaGrid} MediaGrid
 * @typedef {import("app/grid-blocks").GridRow} GridRow
 * @typedef {{files?: Iterable<number | string>, folders?: Iterable<string>}} Removal the files that
 *   went, by ID, and the folders they left, whose rows went with the last of their files
 */

/** How often a change that waits for the person's hand looks whether it is free. */
const HAND_WAIT_MS = 200;

/** The most rows after the focused one that are tried as the next one to take the focus. */
const FOCUS_ROWS_MAX = 400;

/** @type {WeakMap<MediaGrid, {files: Set<string>, folders: Set<string>, timer: number}>} */
const waiting = new WeakMap();

/**
 * Every folder the files were in, and every folder above each, which are the rows a removal can
 * take: a folder of Folder view, a folder of the tree, or a title's card.
 *
 * @param {Iterable<string>} folders
 * @returns {Set<string>}
 */
export function foldersAndAbove(folders) {
    /** @type {Set<string>} */
    const all = new Set();
    for (const folder of folders) {
        let path = toForwardSlashes(folder).replace(/\/+$/, "");
        while (path !== "" && !all.has(path)) {
            all.add(path);
            path = path.slice(0, Math.max(0, path.lastIndexOf("/")));
        }
    }
    return all;
}

/**
 * Whether the person is acting on rows now, so none of them may leave.
 *
 * @param {MediaGrid} grid
 * @param {Set<string>} going the IDs of the rows that may go, folders by their path
 */
export function handIsOn(grid, going) {
    return handIsOnRows()
        || (document.querySelector("body > .ctx-menu") !== null && grid.focusedId !== null && going.has(String(grid.focusedId)));
}

/**
 * The rows that can take the focus when the focused row goes: those after it in their order, and
 * then those before it from the nearest on. Empty when the focus is on no row that may go.
 *
 * @param {MediaGrid} grid
 * @param {Set<string>} going
 * @returns {GridRow[]}
 */
function nextRows(grid, going) {
    const index = grid.focusedId === null || !going.has(String(grid.focusedId)) ? -1 : grid.indexOfId(grid.focusedId);
    if (index < 0) {
        return [];
    }
    /** @type {GridRow[]} */
    const rows = [];
    for (const step of [1, -1]) {
        for (let at = index + step; at >= 0 && rows.length < FOCUS_ROWS_MAX * (step === 1 ? 1 : 2); at += step) {
            const row = grid.rowAt(at);
            if (row === null) {
                break;
            }
            rows.push(row);
        }
    }
    return rows;
}

/**
 * Remembers the focus before rows go, and gives what hands it on once they went.
 *
 * @param {MediaGrid} grid
 * @param {Set<string>} going the IDs of the rows that may go, folders by their path
 * @returns {(stays: (id: string) => boolean, sure?: (id: string) => boolean) => void} called with
 *   whether a row is still in the table, and whether finding the next row proves the focused one
 *   went. It does nothing when the focused row stayed, or when the person moved the focus since.
 */
export function holdFocus(grid, going) {
    const rows = nextRows(grid, going);
    const key = getFocusedKey();
    const focused = String(grid.focusedId);
    return (stays, sure = () => true) => {
        // The media panel of a file that went closes and drops the focus, which is no choice of
        // the person's.
        if (rows.length === 0 || stays(focused) || ![key, ""].includes(getFocusedKey())) {
            return;
        }
        const next = rows.find((row) => stays(String(row.id)));
        if (next !== undefined && sure(String(next.id))) {
            focusRowKey(next.kind === "folder" ? "path:" + next.id : String(next.id));
        }
    };
}

/**
 * The row a reload keeps in place while a context menu is open: the menu's row, which the
 * grid holds as its focused row. Otherwise the grid picks the hovered, focused or top row.
 *
 * @param {MediaGrid} grid
 * @returns {{anchor?: string}}
 */
export function gridReloadAnchor(grid) {
    return document.querySelector("body > .ctx-menu") && grid.focusedId !== null ? {anchor: grid.focusedId} : {};
}

/**
 * Takes the rows of files that went, and of the folders they emptied, out of the grid, once the
 * person's hand is off them. Changes that come while one waits are taken with it. A change that
 * names neither only brought rows, which appear with the reader's place kept the same way.
 *
 * @param {MediaGrid} grid
 * @param {Removal} removal
 */
export function removeRows(grid, removal) {
    const wait = waiting.get(grid) ?? {files: new Set(), folders: new Set(), timer: 0};
    for (const id of removal.files ?? []) {
        wait.files.add(String(id));
    }
    for (const folder of removal.folders ?? []) {
        wait.folders.add(folder);
    }
    waiting.set(grid, wait);
    if (wait.timer === 0) {
        takeRowsOut(grid, wait);
    }
}

/**
 * @param {MediaGrid} grid
 * @param {{files: Set<string>, folders: Set<string>, timer: number}} wait
 */
function takeRowsOut(grid, wait) {
    wait.timer = 0;
    if (grid.signal.aborted) {
        waiting.delete(grid);
        return;
    }
    const going = new Set([...wait.files, ...foldersAndAbove(wait.folders)]);
    if (handIsOn(grid, going)) {
        wait.timer = window.setTimeout(() => takeRowsOut(grid, wait), HAND_WAIT_MS);
        return;
    }
    waiting.delete(grid);
    if (grid.listMode) {
        grid.refreshList([...wait.files], [...wait.folders]);
        return;
    }
    const handOn = holdFocus(grid, going);
    void grid.reloadAfterRemoval({
        ...gridReloadAnchor(grid),
        locate: grid.shell.dataset.view === "folder" ? (rows) => placeInFolders(grid, rows) : undefined,
    }).then((block) => {
        if (block === null) {
            return;
        }
        const places = new Map(block.rows.map((row, place) => [String(row.id), place]));
        // The rows keep their order, so a next row with another row before it in the block leaves
        // no room for the focused one. At the start of a block the focused row may sit in the one
        // before, where it stayed with the files that did not go.
        handOn((id) => places.has(id), (id) => block.page === 1 || (places.get(id) ?? 0) > 0);
    });
}

/**
 * Every folder of Folder view in the table's order, each with its file count, or null when the
 * server could not say or is still sorting them.
 *
 * @param {MediaGrid} grid
 * @returns {Promise<Array<[string, number]> | null>}
 */
async function foldersInOrder(grid) {
    const params = new URLSearchParams(grid.params);
    params.delete("page");
    params.delete("known_total_rows");
    const result = await requestJson("/ui/media/folders?" + params.toString(), {
        headers: {"Accept": "application/json", "X-Requested-With": "XMLHttpRequest"},
        signal: grid.signal,
    });
    const folders = result.data?.data?.folders;
    if (!result.ok || !Array.isArray(folders) || result.data?.data?.sort_pending === true) {
        return null;
    }
    return folders.map((folder) => [String(folder[0]), Math.max(0, Number(folder[1]) || 0)]);
}

/**
 * Where the first of these rows whose folder stayed is now, as a server index, from the list of
 * Folder view's folders. A file whose folder lost files before it sits a few rows nearer to its
 * folder's row than this says, which the block around it covers.
 *
 * @param {MediaGrid} grid
 * @param {{row: GridRow, server: number}[]} rows
 * @returns {Promise<number | null>}
 */
async function placeInFolders(grid, rows) {
    const folders = await foldersInOrder(grid);
    if (folders === null) {
        return null;
    }
    /** @type {Map<string, {at: number, count: number}>} */
    const places = new Map();
    let at = 0;
    for (const [path, count] of folders) {
        places.set(path, {at, count});
        at += 1 + count;
    }
    for (const {row, server} of rows) {
        const path = row.kind === "folder" ? String(row.id) : String(row.attrs.parent_path ?? "");
        const place = places.get(path);
        if (place) {
            const before = row.kind === "folder" ? 0 : server - grid.serverIndexOfId(path);
            return place.at + Math.min(Math.max(0, before), place.count);
        }
    }
    return null;
}
