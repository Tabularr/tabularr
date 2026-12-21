/**
 * Row selection on the canvas grid: the checkbox lane, a click with Shift or Ctrl, select all
 * and folder selection.
 *
 * The selection lives in app/selection-model alone. This module hands the grid's store each
 * row's check state from that model, gives the model the grid's rows to walk, and turns the
 * grid's clicks into model changes. A range over rows the grid does not hold asks the server
 * for them. A folder checked as a unit is asked about by app/folder-coverage, which puts the
 * files the table shows in place of a folder a filter hides some files of.
 */

import {askFolderCoverage, installFolderCoverage} from "app/folder-coverage";
import {onMediaGrid, rowFocusKey} from "app/media-grid";
import {requestJson} from "app/json-request";
import {extractErrorMessage, NOT_REACHED} from "app/core";
import {updatePanelLayout} from "app/panel-layout";
import {addsToSelection, opensTheMenu} from "app/key-caps";
import {collectFilterParams} from "app/presets";
import {clearRowFocus, focusRowKey, getFocusedKey, installRowHand, whileRangeLoads} from "app/row-focus";
import {clearChecksForPlainClick, nextRangeRequest, rangeRequestCurrent} from "app/row-selection";
import {
    applyModelToDom,
    deriveFolderCheckboxState,
    folderShownFilesAllChecked,
    hasAnySelection,
    isPathWithin,
    setSelectionView,
    toggleFile,
    toggleFolder,
} from "app/selection-model";
import {setActionsStatus} from "app/task-picker";
import {appState} from "app/state";

/**
 * The most pages a range fetches to reach rows the grid does not hold. Past it the range
 * takes the held rows alone and says so.
 */
const RANGE_PAGES_MAX = 50;

/**
 * @typedef {import("app/media-grid").MediaGrid} MediaGrid
 * @typedef {import("app/media-grid").GridEvent} GridEvent
 * @typedef {import("app/grid-blocks").GridRow} GridRow
 * @typedef {import("app/grid-store").CheckState} CheckState
 * @typedef {import("app/selection-model").SelectionRow} SelectionRow
 */

/**
 * The row a Shift range starts from: its focus key and its index when it was set. The index
 * stands in only while no held block has the row.
 *
 * @type {{key: string, index: number} | null}
 */
let anchor = null;

let installed = false;

/** Binds the selection to every canvas grid the page builds. */
export function installGridSelection() {
    if (installed) {
        return;
    }
    installed = true;
    installRowHand();
    installFolderCoverage();
    onMediaGrid(bindGridSelection);
}

/**
 * @param {MediaGrid} grid
 */
export function bindGridSelection(grid) {
    anchor = null;
    /** @type {Map<string, CheckState>} */
    const folderStates = new Map();
    const folderState = (/** @type {string} */ path) => {
        let state = folderStates.get(path);
        if (state === undefined) {
            state = deriveFolderCheckboxState(path);
            folderStates.set(path, state);
        }
        return state;
    };
    grid.store.setSelection((row) => checkStateOf(row, folderState));

    const view = {
        fileRows: () => fileRowsOf(grid),
        heldFolderPaths: () => [...grid.heldRows()].filter((row) => row.kind === "folder").map((row) => String(row.id)),
        allRows: () => grid.allRows()?.map(selectionRow) ?? null,
        totalRows: () => grid.totalRows,
        applied: () => {
            folderStates.clear();
            grid.store.changed();
        },
    };
    setSelectionView(view);
    grid.signal.addEventListener("abort", () => setSelectionView(null, view), {once: true});

    grid.onRows((rows) => {
        if (takeRowsIntoSelection(rows)) {
            folderStates.clear();
            grid.store.changed();
        }
        // A select all of the filter's matches draws a folder the table does not show whole as
        // partly checked, which the server says as its row arrives.
        if (appState.selectAllMatching) {
            askFolderCoverage(rows.filter((row) => row.kind === "folder").map((row) => String(row.id)));
        }
    });
    grid.on("click", (event) => onClick(grid, event));
}

/**
 * @param {GridRow} row
 * @param {(path: string) => CheckState} folderState
 * @returns {CheckState}
 */
function checkStateOf(row, folderState) {
    if (row.kind === "folder") {
        return folderState(String(row.id));
    }
    return appState.selectAllMatching || appState.selectedRowIds.has(Number(row.id)) ? "checked" : "unchecked";
}

/**
 * @param {GridRow} row
 * @returns {SelectionRow}
 */
function selectionRow(row) {
    if (row.kind === "folder") {
        return {kind: "folder", id: String(row.id), path: String(row.id)};
    }
    return {
        kind: "file",
        id: Number(row.id),
        path: String(row.attrs.file_path || ""),
        filterMatch: row.attrs.filter_match === true,
    };
}

/**
 * @param {MediaGrid} grid
 * @returns {Generator<SelectionRow>}
 */
function* fileRowsOf(grid) {
    for (const row of grid.heldRows()) {
        if (row.kind === "file") {
            yield selectionRow(row);
        }
    }
}

/**
 * Checks the arriving files that sit under a selected folder, and records the path of each
 * checked one.
 *
 * @param {GridRow[]} rows
 * @returns {boolean} whether the model changed
 */
function takeRowsIntoSelection(rows) {
    if (!hasAnySelection() || appState.selectAllMatching && appState.selectedFolderPaths.size === 0) {
        return false;
    }
    const folders = [...appState.selectedFolderPaths];
    let changed = false;
    for (const row of rows) {
        if (row.kind !== "file") {
            continue;
        }
        const id = Number(row.id);
        const path = String(row.attrs.file_path || "");
        if (path === "") {
            continue;
        }
        if (!appState.selectedRowIds.has(id) && folders.some((folder) => isPathWithin(path, folder))) {
            appState.selectedRowIds.add(id);
            changed = true;
        }
        if (appState.selectedRowIds.has(id) && appState.selectedFileIdToPath.get(id) !== path) {
            appState.selectedFileIdToPath.set(id, path);
            changed = true;
        }
    }
    return changed;
}

/**
 * @param {MediaGrid} grid
 * @param {GridEvent} detail
 */
function onClick(grid, detail) {
    // A feature that bound earlier took the click, such as the status lane opening a task log.
    if (detail.defaultPrevented) {
        return;
    }
    const {row, index, columnKey, act, event} = detail;
    // A Ctrl+click on a Mac is the row menu's right-click, which the menu takes.
    if (opensTheMenu(event)) {
        detail.preventDefault();
        return;
    }
    const onBox = columnKey === "__select" && grid.checkboxesShown;
    // A tag chip or a path crumb acts as it does, and its click selects nothing.
    if (act && !onBox) {
        return;
    }
    const shift = event.shiftKey;
    const ctrl = addsToSelection(event);
    const folder = row.kind === "folder";
    const key = rowFocusKey(row);

    if (onBox) {
        detail.preventDefault();
        if (folder || !shift) {
            toggleRowAt(grid, row, index);
            return;
        }
        nextRangeRequest();
        const checked = !isFileChecked(row);
        toggleFile(Number(row.id), checked, filePathOf(row));
        void selectRangeTo(grid, index, checked);
        afterFileCheck(row, key, checked);
        setGridAnchor(key, index);
        finish();
        return;
    }

    if (shift && !ctrl) {
        detail.preventDefault();
        if (gridRangeStart(grid) === null) {
            // With no anchor yet, this click becomes it.
            setGridAnchor(key, index);
            return;
        }
        if (!folder) {
            toggleFile(Number(row.id), true, filePathOf(row));
        }
        void selectRangeTo(grid, index, true);
        if (!folder) {
            focusRowKey(key);
            appState.lastCheckedRowId = Number(row.id);
        }
        setGridAnchor(key, index);
        finish();
        return;
    }

    if (ctrl || appState.selectMode) {
        detail.preventDefault();
        nextRangeRequest();
        if (!ctrl && event.detail >= 2) {
            return;
        }
        if (folder) {
            const checked = !isFolderChecked(grid, row);
            if (ctrl) {
                checkFocusedRow(grid, key);
            }
            toggleFolder(String(row.id), checked);
            afterFolderCheck(key, checked);
        } else {
            const checked = !isFileChecked(row);
            if (ctrl) {
                checkFocusedRow(grid, key);
            }
            toggleFile(Number(row.id), checked, filePathOf(row));
            afterFileCheck(row, key, checked);
        }
        setGridAnchor(key, index);
        finish();
        return;
    }

    // A plain click replaces the selection with the clicked row's focus. A file row's click
    // goes on to the grid, which focuses it and shows its details.
    clearChecksForPlainClick();
    setGridAnchor(key, index);
    if (folder) {
        focusRowKey(key);
    }
    finish();
}

/**
 * Checks or unchecks one row as a click on its box does: a folder as a unit, and a file, which
 * takes the focus when checked. The row becomes the range anchor.
 *
 * @param {MediaGrid} grid
 * @param {GridRow} row
 * @param {number} index
 */
export function toggleRowAt(grid, row, index) {
    nextRangeRequest();
    const key = rowFocusKey(row);
    const checked = row.kind === "folder" ? !isFolderChecked(grid, row) : grid.store.checkState(row) !== "checked";
    if (row.kind === "folder") {
        toggleFolder(String(row.id), checked);
        afterFolderCheck(key, checked);
    } else {
        toggleFile(Number(row.id), checked, filePathOf(row));
        afterFileCheck(row, key, checked);
    }
    setGridAnchor(key, index);
    finish();
}

/**
 * A checked file takes the focus, and an unchecked one leaves no row focused, because the
 * highlight on it would read as checked and on another row would draw the keys away from it. The
 * file stays the range anchor, where app/grid-keys's Space and arrows go on from.
 *
 * @param {GridRow} row
 * @param {string} key
 * @param {boolean} checked
 */
function afterFileCheck(row, key, checked) {
    afterFolderCheck(key, checked);
    if (checked) {
        appState.lastCheckedRowId = Number(row.id);
    }
}

/**
 * A checked row takes the focus, and an unchecked one leaves no row focused, as
 * {@link afterFileCheck} says.
 *
 * @param {string} key
 * @param {boolean} checked
 */
function afterFolderCheck(key, checked) {
    if (checked) {
        focusRowKey(key);
    } else {
        clearRowFocus();
    }
}

/**
 * Whether a folder's box clears it when clicked: a folder checked as a unit, and a folder the
 * table does not show whole whose every shown file is checked, which reads as partly checked.
 *
 * @param {MediaGrid} grid
 * @param {GridRow} row
 */
function isFolderChecked(grid, row) {
    return grid.store.checkState(row) === "checked" || folderShownFilesAllChecked(String(row.id));
}

/** @param {GridRow} row */
function isFileChecked(row) {
    return appState.selectedRowIds.has(Number(row.id));
}

/** @param {GridRow} row */
function filePathOf(row) {
    return String(row.attrs.file_path || "");
}

/**
 * Makes a row the range anchor, by its focus key and its index.
 *
 * @param {string} key
 * @param {number} index
 */
export function setGridAnchor(key, index) {
    anchor = {key, index};
}

/**
 * The index of the range anchor's row, the row the last click or plain key acted on, or -1.
 *
 * @param {MediaGrid} grid
 * @returns {number}
 */
export function gridAnchorIndex(grid) {
    if (anchor === null) {
        return -1;
    }
    const found = grid.indexOfId(anchor.key.startsWith("path:") ? anchor.key.slice(5) : anchor.key);
    if (found >= 0) {
        return found;
    }
    return anchor.index >= 0 && anchor.index < grid.rowCount ? anchor.index : -1;
}

/** Forgets the range anchor, for the tests. */
export function resetGridSelectionForTests() {
    anchor = null;
    installed = false;
}

/**
 * Checks the focused row before a Ctrl click adds another, only while nothing is checked. A
 * plain click focuses a row without checking it, and that row is the selection a Ctrl click
 * extends, as in a file manager.
 *
 * @param {MediaGrid} grid
 * @param {string} clickedKey
 */
function checkFocusedRow(grid, clickedKey) {
    const focused = getFocusedKey();
    if (focused === "" || focused === clickedKey || hasAnySelection()) {
        return;
    }
    if (focused.startsWith("path:")) {
        toggleFolder(focused.slice(5), true);
        return;
    }
    const row = grid.rowAt(grid.indexOfId(focused));
    toggleFile(Number(focused), true, row ? filePathOf(row) : undefined);
}

/**
 * The index a range starts from: the anchor's row where a held block has it, else the index
 * it had, else the last checked or detail row.
 *
 * @param {MediaGrid} grid
 * @returns {{index: number, id: number | null} | null}
 */
export function gridRangeStart(grid) {
    if (anchor !== null) {
        const id = anchor.key.startsWith("path:") ? anchor.key.slice(5) : anchor.key;
        const found = grid.indexOfId(id);
        const index = found >= 0 ? found : anchor.index;
        if (index >= 0 && index < grid.rowCount) {
            return {index, id: anchor.key.startsWith("path:") ? null : Number(anchor.key)};
        }
    }
    for (const candidate of [appState.lastCheckedRowId, appState.activeDetailRowId]) {
        if (candidate !== null && candidate !== undefined && candidate !== "") {
            const index = grid.indexOfId(candidate);
            if (index >= 0) {
                return {index, id: Number(candidate)};
            }
        }
    }
    return null;
}

/**
 * Checks or unchecks every row from the range's start to an index, files and folders alike.
 * Rows the grid does not hold come from the server: the flat view's ids between two files, or
 * the pages between them. A plain click or a cleared selection meanwhile abandons it.
 *
 * @param {MediaGrid} grid
 * @param {number} toIndex
 * @param {boolean} checked
 */
export async function selectRangeTo(grid, toIndex, checked) {
    const start = gridRangeStart(grid);
    if (start === null) {
        return;
    }
    const low = Math.min(start.index, toIndex);
    const high = Math.max(start.index, toIndex);
    const held = rowsBetween(grid, low, high);
    if (held !== null) {
        applyRange(held, checked);
        return;
    }
    const request = nextRangeRequest();
    const toRow = grid.rowAt(toIndex);
    const flat = grid.shell.dataset.view === "flat";
    let message = "";
    if (flat && checked && start.id !== null && toRow?.kind === "file") {
        message = await whileRangeLoads(selectFlatRangeFromServer(start.id, Number(toRow.id), request));
    } else {
        message = await whileRangeLoads(selectRangeByPages(grid, low, high, checked, request));
    }
    if (request !== rangeRequestCurrent() || grid.signal.aborted) {
        return;
    }
    if (message !== "") {
        setActionsStatus(message, "error");
    }
    finish();
}

/**
 * The rows between two indexes, both included, or null when a block of them is not held.
 *
 * @param {MediaGrid} grid
 * @param {number} low
 * @param {number} high
 * @returns {GridRow[] | null}
 */
function rowsBetween(grid, low, high) {
    /** @type {GridRow[]} */
    const rows = [];
    for (let index = low; index <= high; index++) {
        const row = grid.rowAt(index);
        if (row === null) {
            return null;
        }
        rows.push(row);
    }
    return rows;
}

/**
 * @param {GridRow[]} rows
 * @param {boolean} checked
 */
function applyRange(rows, checked) {
    for (const row of rows) {
        if (row.kind === "folder") {
            toggleFolder(String(row.id), checked);
        } else {
            toggleFile(Number(row.id), checked, filePathOf(row));
        }
    }
}

/**
 * Checks the flat view's files between two ids, which the server reads in the table's order.
 * A 422 means the start is no longer in the table, and the clicked row then stands alone.
 *
 * @param {number} fromId
 * @param {number} toId
 * @param {number} request
 * @returns {Promise<string>} what to tell the reader, or ""
 */
async function selectFlatRangeFromServer(fromId, toId, request) {
    const params = collectFilterParams();
    params.set("view", "flat");
    params.set("from_id", String(fromId));
    params.set("to_id", String(toId));
    const response = await requestJson("/ui/media/ids-in-range?" + params.toString());
    if (request !== rangeRequestCurrent() || response.status === 422) {
        return "";
    }
    const data = response.ok ? response.data : null;
    if (!data?.ok || !Array.isArray(data.ids)) {
        return (response.ok ? extractErrorMessage(data, "Invalid range response") : response.message) + " Only the clicked row was selected.";
    }
    // The paths line up with the ids. The server sends null for a range past what a drag
    // carries.
    const paths = Array.isArray(data.paths) && data.paths.length === data.ids.length ? data.paths : [];
    data.ids.forEach((/** @type {unknown} */ id, /** @type {number} */ index) => {
        const path = paths[index];
        toggleFile(Number(id), true, typeof path === "string" ? path : undefined);
    });
    return "";
}

/**
 * Checks or unchecks the shown rows between two indexes, fetching the pages the grid does not
 * hold. A shown index maps to its server page through the grid's row map, because a collapsed
 * folder hides rows. Past {@link RANGE_PAGES_MAX} pages it takes the held rows alone.
 *
 * @param {MediaGrid} grid
 * @param {number} low
 * @param {number} high
 * @param {boolean} checked
 * @param {number} request
 * @returns {Promise<string>} what to tell the reader, or ""
 */
async function selectRangeByPages(grid, low, high, checked, request) {
    const size = grid.pageSize;
    const pageOf = (/** @type {number} */ index) => Math.floor(grid.rowMap.toServer(index) / size) + 1;
    /** @type {Set<number>} */
    const missing = new Set();
    for (let index = low; index <= high && missing.size <= RANGE_PAGES_MAX; index++) {
        if (grid.rowAt(index) === null) {
            missing.add(pageOf(index));
        }
    }
    /** @type {Map<number, GridRow[]>} */
    const fetched = new Map();
    let message = "";
    if (missing.size > RANGE_PAGES_MAX) {
        message = "The range is too long to load. Only the loaded rows were selected.";
    } else {
        try {
            const pages = [...missing];
            const blocks = await Promise.all(pages.map((page) => grid.fetchPage(page)));
            blocks.forEach((block, position) => fetched.set(pages[position], block.rows || []));
        } catch (error) {
            message = (error instanceof Error ? error.message : NOT_REACHED) + " Only the loaded rows were selected.";
        }
    }
    if (request !== rangeRequestCurrent()) {
        return "";
    }
    /** @type {GridRow[]} */
    const rows = [];
    for (let index = low; index <= high; index++) {
        const server = grid.rowMap.toServer(index);
        const row = grid.rowAt(index) ?? fetched.get(Math.floor(server / size) + 1)?.[server % size] ?? null;
        if (row !== null) {
            rows.push(row);
        }
    }
    applyRange(rows, checked);
    return message;
}

/** Draws the model again and refreshes what follows it: the master box and the band. */
function finish() {
    applyModelToDom();
    updatePanelLayout();
}
