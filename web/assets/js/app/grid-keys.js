/**
 * The media table's keys on the canvas grid: the grid's half of app/table-keys.
 *
 * The keys move app/row-focus's row by index, as a plain click does, and Shift with them
 * checks the rows from the range anchor to the new row in place of the rows checked before. A move
 * to a row whose block has not arrived scrolls there and lands once the block is in. The
 * commands and their design are app/table-keys's.
 */

import {openDetailForFile} from "app/detail-panel";
import {gridAnchorIndex, selectRangeTo, setGridAnchor, gridRangeStart, toggleRowAt} from "app/grid-selection";
import {gridRowElement} from "app/grid-row-element";
import {rowFocusKey} from "app/media-grid";
import {updatePanelLayout} from "app/panel-layout";
import {focusRowKey, getFocusedKey, onFocusKeyChange} from "app/row-focus";
import {clearChecksForPlainClick} from "app/row-selection";
import {applyModelToDom, hasAnySelection} from "app/selection-model";
import {appState} from "app/state";
import {showCardTitle} from "app/grid-folders";
import {enterTitle, navigateToFolderPath} from "app/tree-view";
import {openMediaRow} from "app/preview-modals";

/** How long a move shows the row's details after, which a quick next key replaces. */
const DETAIL_DELAY_MS = 200;

/**
 * How long a move waits for the block of the row it moves to, as long as the grid waits for a
 * block. A block deep in an unfiltered table can take tens of seconds on a slow server.
 */
const ROW_WAIT_MS = 45000;

/**
 * @typedef {import("app/media-grid").MediaGrid} MediaGrid
 * @typedef {import("app/grid-blocks").GridRow} GridRow
 */

/**
 * The row the keys last landed on, by key and index, so a move from a row no held block has
 * starts from where it was, and the index a move waiting for its block is going to.
 *
 * @type {{key: string, index: number} | null}
 */
let landed = null;

/** @type {number | null} */
let pendingIndex = null;

/** The number of the latest move, so a move a newer key replaced while it waited lands nowhere. */
let moveSeq = 0;

/** @type {number | null} */
let detailTimer = null;

/** Forgets the keys' state, for the tests. */
export function resetGridKeysForTests() {
    landed = null;
    pendingIndex = null;
    moveSeq = 0;
    if (detailTimer !== null) {
        window.clearTimeout(detailTimer);
        detailTimer = null;
    }
}

/**
 * The index of the focused row, or -1 when no row is focused.
 *
 * @param {MediaGrid} grid
 * @returns {number}
 */
export function currentIndex(grid) {
    if (pendingIndex !== null) {
        return pendingIndex;
    }
    const key = getFocusedKey();
    if (key === "") {
        return -1;
    }
    const found = grid.indexOfId(key.startsWith("path:") ? key.slice(5) : key);
    if (found >= 0) {
        return found;
    }
    return landed !== null && landed.key === key && landed.index < grid.rowCount ? landed.index : -1;
}

/**
 * The index of the row the keys stand on: the focused row, else the row the last click or key
 * acted on, or -1. A click that unchecks a row leaves no row focused, so Space checks that row
 * again and an arrow moves on from it, as after any other click. A menu item's key acts on the
 * focused row alone, so a row a click unchecked is never its target.
 *
 * @param {MediaGrid} grid
 * @returns {number}
 */
function keysIndex(grid) {
    const index = currentIndex(grid);
    return index >= 0 ? index : gridAnchorIndex(grid);
}

/**
 * How many rows one screen of the grid holds, less one, so a page move keeps a row in view.
 *
 * @param {MediaGrid} grid
 */
export function pageRows(grid) {
    return Math.max(grid.perLine, grid.pageRows() - grid.perLine);
}

/**
 * Moves the focus by `delta` rows, or checks the rows from the anchor to there. A view of cards
 * moves up and down by whole lines, which the caller's delta counts.
 *
 * @param {MediaGrid} grid
 * @param {number} delta
 * @param {boolean} extend
 * @returns {boolean}
 */
export function moveBy(grid, delta, extend) {
    if (grid.rowCount === 0) {
        return false;
    }
    const index = keysIndex(grid);
    const wanted = index < 0 ? 0 : Math.min(grid.rowCount - 1, Math.max(0, index + delta));
    if (wanted !== index) {
        void land(grid, wanted, extend);
    }
    // The key is spent at the table's end too, so the page behind it does not scroll.
    return true;
}

/**
 * Moves the focus to the first or the last row.
 *
 * @param {MediaGrid} grid
 * @param {"up" | "down"} direction
 * @param {boolean} extend
 * @returns {boolean}
 */
export function moveToEdge(grid, direction, extend) {
    if (grid.rowCount === 0) {
        return false;
    }
    void land(grid, direction === "up" ? 0 : grid.rowCount - 1, extend);
    return true;
}

/**
 * Makes the row at an index the focused row, as a plain click does, or checks from the anchor
 * to it. A plain move clears the checked rows, unless quick select mode keeps them, and shows the
 * row's details a moment later. A move with Shift keeps the anchor where it was, so moving
 * back shrinks the range as in Explorer.
 *
 * @param {MediaGrid} grid
 * @param {number} index
 * @param {boolean} extend
 */
async function land(grid, index, extend) {
    const from = keysIndex(grid);
    const seq = ++moveSeq;
    pendingIndex = index;
    const row = await rowWhenHeld(grid, index);
    if (seq !== moveSeq) {
        return;
    }
    pendingIndex = null;
    if (row === null || grid.signal.aborted) {
        return;
    }
    const key = rowFocusKey(row);
    if (extend) {
        if (gridRangeStart(grid) === null) {
            const start = from >= 0 ? grid.rowAt(from) : null;
            setGridAnchor(start ? rowFocusKey(start) : key, start ? from : index);
        }
        clearChecksForPlainClick();
        void selectRangeTo(grid, index, true);
    } else {
        if (!appState.selectMode) {
            clearChecksForPlainClick();
        }
        setGridAnchor(key, index);
    }
    focusRowKey(key);
    landed = {key, index};
    grid.scrollToIndex(index);
    applyModelToDom();
    updatePanelLayout();
    if (!extend && !appState.selectMode) {
        showDetailsSoon(row, key);
    }
}

/**
 * The row at an index, at once when its block is held, else once the grid has scrolled to it
 * and its block arrived. Null when it does not arrive in time. A focus another hand moves,
 * such as a click, or the grid's end gives the move up at once, so the next key starts from
 * the focused row rather than from where the move was going.
 *
 * @param {MediaGrid} grid
 * @param {number} index
 * @returns {Promise<GridRow | null>}
 */
function rowWhenHeld(grid, index) {
    const held = grid.rowAt(index);
    if (held !== null) {
        return Promise.resolve(held);
    }
    grid.scrollToIndex(index);
    return new Promise((resolve) => {
        /** @param {GridRow | null} row */
        const finish = (row) => {
            window.clearTimeout(timer);
            stopRows();
            stopFocus();
            grid.signal.removeEventListener("abort", abandon);
            resolve(row);
        };
        const abandon = () => {
            moveSeq += 1;
            pendingIndex = null;
            finish(null);
        };
        const timer = window.setTimeout(() => finish(null), ROW_WAIT_MS);
        const stopRows = grid.onRows(() => {
            const row = grid.rowAt(index);
            if (row !== null) {
                finish(row);
            }
        });
        const stopFocus = onFocusKeyChange(abandon);
        grid.signal.addEventListener("abort", abandon, {once: true});
    });
}

/**
 * Shows a file's details once the keys rest, so holding an arrow fetches one detail.
 *
 * @param {GridRow} row
 * @param {string} key
 */
function showDetailsSoon(row, key) {
    if (detailTimer !== null) {
        window.clearTimeout(detailTimer);
    }
    detailTimer = window.setTimeout(() => {
        detailTimer = null;
        if (getFocusedKey() !== key) {
            return;
        }
        if (row.kind === "file") {
            openFileDetails(row, key);
        } else if (row.attrs.title_id) {
            showCardTitle(row);
        }
    }, DETAIL_DELAY_MS);
}

/**
 * The focused row, or null.
 *
 * @param {MediaGrid} grid
 * @returns {{row: GridRow, index: number} | null}
 */
function focused(grid) {
    const index = currentIndex(grid);
    const row = index >= 0 ? grid.rowAt(index) : null;
    return row === null ? null : {row, index};
}

/**
 * Checks or unchecks the row the keys stand on, as a click on its box does.
 *
 * @param {MediaGrid} grid
 * @returns {boolean}
 */
export function toggleRow(grid) {
    const index = keysIndex(grid);
    const row = index >= 0 ? grid.rowAt(index) : null;
    if (row === null) {
        return false;
    }
    toggleRowAt(grid, row, index);
    return true;
}

/**
 * Shows the focused file's details at once.
 *
 * @param {MediaGrid} grid
 * @returns {boolean}
 */
export function showDetails(grid) {
    const current = focused(grid);
    if (current === null || (current.row.kind !== "file" && !current.row.attrs.title_id)) {
        return false;
    }
    if (detailTimer !== null) {
        window.clearTimeout(detailTimer);
        detailTimer = null;
    }
    if (current.row.kind === "file") {
        openFileDetails(current.row, rowFocusKey(current.row));
    } else {
        showCardTitle(current.row);
    }
    return true;
}

/**
 * Shows a file's details and keeps the focus on its row, which opening the details of a file
 * with no row element clears.
 *
 * @param {GridRow} row
 * @param {string} key
 */
function openFileDetails(row, key) {
    openDetailForFile(Number(row.id));
    focusRowKey(key);
}

/**
 * Opens the focused row as a double click does: a folder opens, and a file opens in its
 * preview or this machine's player.
 *
 * @param {MediaGrid} grid
 * @returns {boolean}
 */
export function openRow(grid) {
    const current = focused(grid);
    if (current === null) {
        return false;
    }
    if (current.row.kind === "folder") {
        if (current.row.attrs.title_id) {
            enterTitle(current.row);
        } else {
            navigateToFolderPath(String(current.row.id));
        }
        return true;
    }
    return current.row.kind === "file" && openMediaRow(gridRowElement(grid, current.row, {cells: true}));
}

/**
 * Opens the focused row's menu below it, as a right-click on it does, through the grid's
 * contextmenu event.
 *
 * @param {MediaGrid} grid
 * @returns {boolean}
 */
export function openRowMenu(grid) {
    const current = focused(grid);
    if (current === null) {
        return false;
    }
    grid.scrollToIndex(current.index);
    const rect = grid.rowRect(current.index);
    if (rect === null) {
        return false;
    }
    grid.canvas.dispatchEvent(new MouseEvent("contextmenu", {
        bubbles: true,
        cancelable: true,
        clientX: rect.left + 40,
        clientY: rect.bottom - 1,
    }));
    return true;
}

/**
 * The row a menu item's key acts on, as a copy of the row the table's menu reads: the focused
 * row, unless rows are checked and it is not one of them, and then a checked row the grid holds,
 * so the item acts on the selection as its menu would.
 *
 * @param {MediaGrid} grid
 * @returns {HTMLTableRowElement | null}
 */
export function menuRow(grid) {
    const current = focused(grid);
    if (current !== null && (!hasAnySelection() || grid.store.checkState(current.row) === "checked")) {
        return gridRowElement(grid, current.row);
    }
    if (!hasAnySelection()) {
        return null;
    }
    for (const row of grid.heldRows()) {
        if ((row.kind === "file" || row.kind === "folder") && grid.store.checkState(row) === "checked") {
            return gridRowElement(grid, row);
        }
    }
    return null;
}
