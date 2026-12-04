/**
 * The folder view's folder rows on the canvas grid.
 *
 * A click on a folder's chevron or icon collapses or expands it. A plain click on the rest of
 * the row shows the title the folder belongs to, a moment later so a double click can open
 * the folder instead. A double click opens it, which the Double-click opens folders setting
 * decides: the folder becomes the table's root, or it collapses or expands. The grid draws
 * every state; this module only changes it. In the tree view app/grid-tree opens and closes
 * the folders. A card of the Posters view is a folder row too: a click shows its title, and a
 * double click goes into it.
 *
 * Collapse All and Expand All act on every folder of Folder view at once. The page holds only
 * the rows near the screen, so Collapse All asks GET /ui/media/folders for every folder's place
 * and file count in one answer of one row per folder, and Expand All shows every folder's files
 * again with no request. The view keeps which folders are collapsed as one choice with its
 * exceptions, see `choice`.
 */

import {loadTitleInDetailShell} from "app/detail-panel";
import {enterTitle, navigateToFolderPath, showFolderTitle} from "app/tree-view";
import {dom} from "app/dom";
import {appState} from "app/state";
import {onMediaGrid, rowFocusKey} from "app/media-grid";
import {treeFor} from "app/grid-tree";
import {focusRowKey, getFocusedKey} from "app/row-focus";
import {requestJson} from "app/json-request";
import {toast} from "app/toast";

/** How long a plain click waits for a second click before it shows the folder's title. */
export const FOLDER_CLICK_DELAY_MS = 220;

/**
 * @typedef {import("app/media-grid").MediaGrid} MediaGrid
 * @typedef {import("app/media-grid").GridEvent} GridEvent
 */

/** Where the tab keeps Folder view's choice of open and collapsed folders, see `choice`. */
const CHOICE_KEY = "tabularr.folder-view.folders";

/**
 * Folder view's open and collapsed folders, as one choice for the whole view and the folders
 * that differ from it: every folder open but the exceptions, or every folder collapsed but
 * them. Collapse All and Expand All set the choice and forget the exceptions, and a folder the
 * reader collapses or expands by itself becomes an exception, or stops being one. The tab keeps
 * the choice in its session storage, so a sort, a filter, and a reload of the page keep it,
 * which needs no stored entry for each of thousands of folders.
 *
 * @type {{collapsed: boolean, exceptions: Set<string>}}
 */
let choice = readChoice();

/** @returns {{collapsed: boolean, exceptions: Set<string>}} */
function readChoice() {
    try {
        const stored = JSON.parse(window.sessionStorage.getItem(CHOICE_KEY) || "null");
        if (stored && typeof stored === "object" && Array.isArray(stored.exceptions)) {
            return {collapsed: stored.collapsed === true, exceptions: new Set(stored.exceptions.map(String))};
        }
    } catch {
        // Storage a browser refuses, or a value that is no longer JSON, keeps every folder open.
    }
    return {collapsed: false, exceptions: new Set()};
}

function saveChoice() {
    try {
        if (!choice.collapsed && choice.exceptions.size === 0) {
            window.sessionStorage.removeItem(CHOICE_KEY);
        } else {
            window.sessionStorage.setItem(CHOICE_KEY, JSON.stringify({collapsed: choice.collapsed, exceptions: [...choice.exceptions]}));
        }
    } catch {
        // A full or refused storage keeps the choice for this page alone.
    }
}

/**
 * Records a folder the reader collapsed or expanded by itself: an exception to the choice for
 * the whole view, or no longer one when it now matches the choice.
 *
 * @param {string} path
 * @param {boolean} collapsed
 */
function noteFolder(path, collapsed) {
    if (collapsed === choice.collapsed) {
        choice.exceptions.delete(path);
    } else {
        choice.exceptions.add(path);
    }
    saveChoice();
}

/** Whether Folder view's choice is every folder collapsed, for the table options and tests. */
export function foldersCollapsed() {
    return choice.collapsed;
}

/** Forgets the kept choice, for tests. */
export function resetFolderChoiceForTests() {
    choice = {collapsed: false, exceptions: new Set()};
    saveChoice();
}

/**
 * Whether a grid is Folder view's, whose folders hide their files rather than load children.
 *
 * @param {MediaGrid | null} grid
 * @returns {grid is MediaGrid}
 */
function isFolderView(grid) {
    return grid !== null && !grid.listMode && grid.shell?.dataset?.view === "folder";
}

/** The grid of each Collapse All in flight, so a second press or an Expand All replaces it. */
const collapsing = new WeakMap();

/**
 * Collapse All in Folder view: every folder hides its files, from one request that answers
 * each folder's place and file count without the files. The folders the reader expanded by
 * themselves since stay open only until this, which forgets them.
 *
 * @param {MediaGrid | null} grid
 * @param {{keepExceptions?: boolean}} [options] keepExceptions leaves the folders the reader
 *   expanded open, as drawing the view again does
 * @returns {Promise<boolean>} whether the folders collapsed
 */
export async function collapseAllFolders(grid, options = {}) {
    if (!isFolderView(grid)) {
        return false;
    }
    if (!options.keepExceptions) {
        choice = {collapsed: true, exceptions: new Set()};
        saveChoice();
    }
    collapsing.get(grid)?.abort();
    const controller = new AbortController();
    collapsing.set(grid, controller);
    const stop = () => controller.abort();
    grid.signal.addEventListener("abort", stop, {once: true});
    const params = new URLSearchParams(grid.params);
    params.delete("page");
    params.delete("known_total_rows");
    const result = await requestJson("/ui/media/folders?" + params.toString(), {
        headers: {"Accept": "application/json", "X-Requested-With": "XMLHttpRequest"},
        signal: controller.signal,
    });
    grid.signal.removeEventListener("abort", stop);
    if (controller.signal.aborted || grid.signal.aborted) {
        return false;
    }
    collapsing.delete(grid);
    const folders = result.data?.data?.folders;
    if (!result.ok || !Array.isArray(folders)) {
        if (result.data !== null) {
            toast.error(`Could not collapse the folders. ${result.message || "The folders could not be listed."}`);
        }
        return false;
    }
    if (!choice.collapsed) {
        // Expand All came while the folders were being listed.
        return false;
    }
    if (result.data?.data?.sort_pending === true) {
        // An order by a folder column that is still being worked out lists no folders yet, so
        // the rows stay as they are, and the choice holds for the grid the sorted table builds.
        toast.info("The folders are still being sorted, so Collapse All waits. Try it again in a moment.");
        return false;
    }
    /** @type {Array<[string, number, number]>} */
    const runs = [];
    let position = 0;
    for (const folder of folders) {
        const path = String(folder[0]);
        const count = Math.max(0, Number(folder[1]) || 0);
        if (count > 0 && !choice.exceptions.has(path)) {
            runs.push([path, position + 1, count]);
        }
        position += 1 + count;
    }
    grid.collapseFolders(runs);
    return true;
}

/**
 * Expand All in Folder view: every folder shows its files, which the grid holds or loads in
 * blocks as the view scrolls, so it asks nothing of the server.
 *
 * @param {MediaGrid | null} grid
 * @returns {boolean} whether it was Folder view's grid
 */
export function expandAllFolders(grid) {
    if (!isFolderView(grid)) {
        return false;
    }
    choice = {collapsed: false, exceptions: new Set()};
    saveChoice();
    collapsing.get(grid)?.abort();
    collapsing.delete(grid);
    grid.expandFolders();
    return true;
}

/**
 * Applies the kept choice to a Folder view grid the page just built: every folder collapsed
 * but the exceptions, or the exceptions collapsed as their rows arrive.
 *
 * @param {MediaGrid} grid
 */
function applyChoice(grid) {
    // A count that changes moves the folders, which the outline places again.
    let total = grid.totalRows;
    grid.onRows(() => {
        if (choice.collapsed && grid.totalRows !== total && !collapsing.has(grid)) {
            total = grid.totalRows;
            void collapseAllFolders(grid, {keepExceptions: true});
        }
    });
    if (choice.collapsed) {
        void collapseAllFolders(grid, {keepExceptions: true});
        return;
    }
    if (choice.exceptions.size === 0) {
        return;
    }
    /** @param {import("app/grid-blocks").GridRow[]} rows */
    const collapseExceptions = (rows) => {
        if (choice.collapsed) {
            return;
        }
        for (const row of rows) {
            const path = String(row.id);
            if (row.kind === "folder" && choice.exceptions.has(path) && !grid.isCollapsed(path)) {
                grid.collapse(path);
            }
        }
    };
    for (const [, rows] of grid.blocks.held()) {
        collapseExceptions(rows);
    }
    grid.onRows(collapseExceptions);
}

/**
 * Collapses an expanded folder row, or expands a collapsed one. In the tree view the tree
 * opens or closes it, fetching its children the first time.
 *
 * @param {MediaGrid} grid
 * @param {number | string} id the folder's path
 * @returns {boolean} whether it changed
 */
export function toggleFolder(grid, id) {
    const tree = treeFor(grid);
    if (tree) {
        return tree.toggle(id);
    }
    const changed = grid.isCollapsed(id) ? grid.expand(id) : grid.collapse(id);
    if (changed && isFolderView(grid)) {
        noteFolder(String(id), grid.isCollapsed(id));
    }
    return changed;
}

/** Whether the folder rows take every grid the page builds yet. */
let bound = false;

/** Binds the folder rows to every canvas grid the page builds from now on. */
export function initGridFolders() {
    if (!bound) {
        bound = true;
        onMediaGrid(wireFolders);
    }
}

/**
 * Wires one grid's folder rows. Its handlers and a click still waiting go with the grid.
 *
 * @param {MediaGrid} grid
 */
export function wireFolders(grid) {
    /** @type {number} */
    let pending = 0;
    const cancel = () => {
        window.clearTimeout(pending);
        pending = 0;
    };

    grid.signal.addEventListener("abort", () => cancel(), {once: true});
    if (isFolderView(grid)) {
        applyChoice(grid);
    }

    grid.on("click", (detail) => {
        if (detail.row.kind !== "folder") {
            return;
        }
        const event = /** @type {MouseEvent} */ (detail.event);
        if (detail.act?.toggle) {
            detail.preventDefault();
            cancel();
            toggleFolder(grid, detail.row.id);
            return;
        }
        if (detail.act || event.shiftKey || event.ctrlKey || event.metaKey || appState.selectMode) {
            return;
        }
        cancel();
        // The second click of a double click leaves the row to the double click.
        if (event.detail >= 2) {
            detail.preventDefault();
            return;
        }
        const path = String(detail.row.attrs.path ?? detail.row.id);
        // A folder whose name is not UTF-8 arrives without its path, and nothing opens it.
        if (path === "") {
            return;
        }
        const row = detail.row;
        const key = rowFocusKey(row);
        pending = window.setTimeout(() => {
            pending = 0;
            if (row.attrs.title_id) {
                showCardTitle(row);
            } else {
                showFolderTitle(path, () => holdFocus(key));
            }
        }, FOLDER_CLICK_DELAY_MS);
    });

    grid.on("dblclick", (detail) => {
        if (detail.row.kind !== "folder" || detail.act) {
            return;
        }
        detail.preventDefault();
        cancel();
        const path = String(detail.row.attrs.path ?? detail.row.id);
        if (path !== "" && detail.row.attrs.title_id) {
            enterTitle(detail.row);
        } else if (path !== "") {
            openFolder(grid, detail.row.id, path);
        }
    });
}

/**
 * Shows the details of the title a Posters view card stands for, and keeps the focus on the card.
 *
 * @param {import("app/grid-blocks").GridRow} row
 */
export function showCardTitle(row) {
    const path = String(row.attrs.path ?? row.id);
    const restore = holdFocus(rowFocusKey(row));
    loadTitleInDetailShell(Number(row.attrs.title_id), path);
    restore();
}

/**
 * Opens a folder row as a double click does. With the setting on, which is the default, the
 * folder becomes the table's root. Off, it collapses or expands.
 *
 * @param {MediaGrid} grid
 * @param {number | string} id
 * @param {string} path
 */
export function openFolder(grid, id, path) {
    if (dom.tableWrapper()?.getAttribute("data-tree-double-click-navigate") !== "0") {
        navigateToFolderPath(path);
        return;
    }
    toggleFolder(grid, id);
}

/**
 * Keeps a folder row's focus through the side panel's change, which drops the focus. Returns
 * what puts it back, when the row had it.
 *
 * @param {string} key the row's focus key
 * @returns {() => void}
 */
function holdFocus(key) {
    const held = getFocusedKey() === key;
    return () => {
        if (held && getFocusedKey() !== key) {
            focusRowKey(key);
        }
    };
}
