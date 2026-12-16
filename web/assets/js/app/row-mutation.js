import {liveUpdateLog} from "app/core";
import {updatePanelLayout} from "app/panel-layout";
import {collectFilterParams} from "app/presets";
import {carryRowFocusToReplacement} from "app/row-focus";
import {syncMasterCheckbox} from "app/row-selection";
import {transferRowLane} from "app/row-status";
import {selectFile} from "app/selection-model";
import {fetchTableIfRowsArrivedUnderEmptyOverlay, fetchTableIfScanningOverlayShown} from "app/table-layout";
import {appState} from "app/state";
import {getMediaGrid, onMediaGrid} from "app/media-grid";
import {settleRows} from "app/grid-pending";
import {requestJson} from "app/json-request";

// Selection carried through a change.

/**
 * Moves a selected file's place in the selection to the files a task replaced it with.
 *
 * The old id no longer exists, so a task launched from the selection would miss the file the
 * user picked. A replacement the grid does not hold yet is selected by id, and the selection
 * model records its path when its block arrives.
 * @param {number} oldId
 * @param {number[]} newIds
 */
function carrySelectionToReplacement(oldId, newIds) {
    const wasSelected = appState.selectedRowIds.has(oldId);
    appState.selectedRowIds.delete(oldId);
    appState.selectedFileIdToPath.delete(oldId);
    newIds.forEach((newId) => {
        if (newId === oldId) {
            return;
        }
        if (!wasSelected) {
            appState.selectedRowIds.delete(newId);
            appState.selectedFileIdToPath.delete(newId);
            return;
        }
        const grid = getMediaGrid();
        const index = grid ? grid.indexOfId(newId) : -1;
        const path = index >= 0 ? String(grid?.rowAt(index)?.attrs.file_path || "") : "";
        selectFile(newId, path || undefined);
    });
}

/**
 * Drops a file that left the result from the selection model, whether the grid holds its row
 * or not.
 *
 * Its row stays drawn until the grid's reload replaces it, so the rows move once.
 * @param {number} id
 * @returns {boolean} whether the file was selected
 */
function dropFromSelection(id) {
    if (id <= 0) {
        return false;
    }
    // A row the user selected and then scrolled past is cleaned too, because selection is
    // keyed by id and path.
    const wasSelected = appState.selectedRowIds.has(id);
    appState.selectedRowIds.delete(id);
    appState.selectedFileIdToPath.delete(id);
    return wasSelected;
}

// The canvas grid's executor.

/** How long a burst of row changes gathers before the grid acts on it. */
const GRID_MUTATION_DEBOUNCE_MS = 150;

/**
 * The most rows on screen a burst of replacements fetches one by one. More than this reloads
 * the visible blocks instead, which is one or two requests rather than one a row.
 */
const GRID_ROW_FETCHES_MAX = 8;

/** How long a row asked to flash waits for its block before the flash is given up. */
const GRID_FLASH_WAIT_MS = 5000;

/** The most single-row requests the grid has in flight at once. */
const GRID_ROW_FETCH_CONCURRENCY = 4;

/** How long a single-row request may take before it is given up. */
const GRID_ROW_TIMEOUT_MS = 45000;

/**
 * The grid's pending work: the rows to replace, whether to reload, and the rows to flash when
 * their block arrives, by when they were asked.
 */
const gridPending = {
    /** @type {Set<number>} */
    replace: new Set(),
    /** The rows that went or were replaced by others, whose folders a list grid lists again. @type {Set<number>} */
    gone: new Set(),
    /** Whether a row came that no held row names, which a list grid finds only by a reload. */
    inserted: false,
    /** Every file the burst names, which the media panel reads to tell whether its row changed. @type {Set<number>} */
    named: new Set(),
    /** The file that replaced each file, by the file it replaced. @type {Map<number, number>} */
    replacedBy: new Map(),
    reload: false,
    /** @type {Map<number, number>} */
    flash: new Map(),
    timer: 0,
};

/**
 * Flashes the rows a reload was asked to flash as their blocks arrive, and fetches the table
 * when they arrive under the empty state. Bound to each grid the page builds.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 */
function bindGridFlashes(grid) {
    grid.onRows((rows) => {
        // Rows drawn under the empty state stay hidden behind it, so the table is fetched.
        if (fetchTableIfRowsArrivedUnderEmptyOverlay(rows.length)) {
            return;
        }
        if (gridPending.flash.size === 0) {
            return;
        }
        const now = performance.now();
        /** @type {number[]} */
        const due = [];
        for (const row of rows) {
            const id = Number(row.id);
            const asked = gridPending.flash.get(id);
            if (asked !== undefined) {
                gridPending.flash.delete(id);
                if (now - asked < GRID_FLASH_WAIT_MS) {
                    due.push(id);
                }
            }
        }
        if (due.length > 0) {
            grid.store.setMany(due, {flashAt: now});
        }
    });
}

/** Flashes the grid's rows, and starts its executor on every grid the page builds. */
export function initGridRowMutations() {
    onMediaGrid(bindGridFlashes);
}

/**
 * Gathers a change for the grid's next pass, which runs once a burst goes quiet.
 *
 * @param {{replace?: number[], gone?: number[], inserted?: boolean, reload?: boolean, flash?: number[]}} change
 */
function scheduleGridMutation(change) {
    const now = performance.now();
    for (const id of change.replace ?? []) {
        gridPending.replace.add(id);
        gridPending.named.add(id);
    }
    for (const id of change.gone ?? []) {
        gridPending.gone.add(id);
        gridPending.named.add(id);
    }
    for (const id of change.flash ?? []) {
        gridPending.named.add(id);
    }
    gridPending.inserted = gridPending.inserted || Boolean(change.inserted);
    for (const id of change.flash ?? []) {
        gridPending.flash.set(id, now);
    }
    gridPending.reload = gridPending.reload || Boolean(change.reload);
    window.clearTimeout(gridPending.timer);
    gridPending.timer = window.setTimeout(runGridMutations, GRID_MUTATION_DEBOUNCE_MS);
}

/**
 * The row a reload keeps in place while a context menu is open: the menu's row, which the
 * grid holds as its focused row. Otherwise the grid picks the hovered, focused or top row.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 * @returns {{anchor?: string}}
 */
function gridReloadAnchor(grid) {
    return document.querySelector("body > .ctx-menu") && grid.focusedId !== null ? {anchor: grid.focusedId} : {};
}

/**
 * Runs a burst's gathered changes. Rows on screen that changed in place are fetched one by
 * one and swapped, up to a few. Past that, or when rows came or went, the visible blocks are
 * fetched again in one reload, which also counts the rows again. Held rows off screen are
 * fetched again when they come into view.
 */
function runGridMutations() {
    gridPending.timer = 0;
    const grid = getMediaGrid();
    const replace = [...gridPending.replace];
    const gone = [...gridPending.gone];
    const inserted = gridPending.inserted;
    let reload = gridPending.reload;
    const redrawn = {ids: new Set(gridPending.named), replacedBy: new Map(gridPending.replacedBy)};
    gridPending.replace.clear();
    gridPending.gone.clear();
    gridPending.named.clear();
    gridPending.replacedBy.clear();
    gridPending.inserted = false;
    gridPending.reload = false;
    if (!grid) {
        gridPending.flash.clear();
        return;
    }
    // The media panel shows a row's file or title, so it reads which rows the burst draws
    // again, once for the burst however many rows it names.
    document.dispatchEvent(new CustomEvent("media-rows-redrawn", {detail: redrawn}));
    if (grid.listMode) {
        runListGridMutations(grid, replace, gone, inserted);
        return;
    }
    const {visible, held} = gridRowIds(grid);
    const shown = replace.filter((id) => visible.has(String(id)));
    const offScreen = replace.filter((id) => !visible.has(String(id)) && held.has(String(id)));
    if (shown.length > GRID_ROW_FETCHES_MAX) {
        reload = true;
        for (const id of shown) {
            gridPending.flash.set(id, performance.now());
        }
    }
    if (reload) {
        grid.reload(gridReloadAnchor(grid));
        liveUpdateLog("row-mutation.grid.reload", {replaced: replace.length, shown: shown.length});
        return;
    }
    if (offScreen.length > 0) {
        grid.refreshRows(offScreen);
    }
    for (const id of shown) {
        void replaceGridRow(grid, id);
    }
}

/**
 * Runs a burst on a list grid, such as the tree view's. The rows route does not serve its
 * rows, so its holder lists again the folders of the rows that changed, went or were replaced,
 * and the fresh copies flash as they arrive. A row that came is found by a reload, which lists
 * the folders on screen again.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 * @param {number[]} replace
 * @param {number[]} gone
 * @param {boolean} inserted
 */
function runListGridMutations(grid, replace, gone, inserted) {
    const {held} = gridRowIds(grid);
    const changed = replace.filter((id) => held.has(String(id)));
    const now = performance.now();
    changed.forEach((id) => gridPending.flash.set(id, now));
    const named = [...changed, ...gone.filter((id) => held.has(String(id)))];
    if (named.length > 0) {
        grid.refreshRows(named);
    }
    if (inserted) {
        grid.reload();
    }
    liveUpdateLog("row-mutation.grid.list", {changed: changed.length, named: named.length, inserted});
}

/**
 * The ids of the rows the grid shows and of every row it holds, read once for a burst rather
 * than searched for each id.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 */
function gridRowIds(grid) {
    const {first, count} = grid.visibleRange();
    /** @type {Set<string>} */
    const visible = new Set();
    for (let index = first; index < first + count; index++) {
        const row = grid.rowAt(index);
        if (row) {
            visible.add(String(row.id));
        }
    }
    /** @type {Set<string>} */
    const held = new Set();
    for (const row of grid.heldRows()) {
        held.add(String(row.id));
    }
    return {visible, held};
}

/** @type {Array<() => void>} */
const gridRowFetchQueue = [];
let gridRowFetches = 0;

/**
 * Runs a single-row request when fewer than the most are in flight.
 *
 * @template T
 * @param {() => Promise<T>} request
 * @returns {Promise<T>}
 */
function limitGridRowFetch(request) {
    return new Promise((resolve, reject) => {
        const start = () => {
            gridRowFetches += 1;
            request().then(resolve, reject).finally(() => {
                gridRowFetches -= 1;
                gridRowFetchQueue.shift()?.();
            });
        };
        if (gridRowFetches < GRID_ROW_FETCH_CONCURRENCY) {
            start();
        } else {
            gridRowFetchQueue.push(start);
        }
    });
}

/**
 * Fetches one row from GET /ui/media/rows/{id} and swaps it into the grid with a flash. A
 * row that no longer exists, or whose filter match changed, reloads instead, because the row
 * count, the footer's matches and the folder's match badge move with it. A row the request
 * could not load stays as it was.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 * @param {number} id
 */
async function replaceGridRow(grid, id) {
    const params = collectFilterParams();
    // A request that never answers would hold its place in the limit for the page's life, so
    // it has the deadline a block request has.
    const result = await limitGridRowFetch(() => {
        const abort = new AbortController();
        const deadline = window.setTimeout(() => abort.abort(), GRID_ROW_TIMEOUT_MS);
        return requestJson("/ui/media/rows/" + id + "?" + params.toString(), {
            headers: {"Accept": "application/json", "X-Requested-With": "XMLHttpRequest"},
            signal: abort.signal,
        }).finally(() => window.clearTimeout(deadline));
    });
    if (getMediaGrid() !== grid) {
        return;
    }
    if (!result.ok || !result.data?.data) {
        liveUpdateLog("row-mutation.grid.row-failed", {mediaFileId: id, status: result.status}, "warn");
        return;
    }
    /** @type {import("app/grid-blocks").GridRow | null} */
    const fresh = result.data.data.row ?? null;
    const index = grid.indexOfId(id);
    const held = index >= 0 ? grid.rowAt(index) : null;
    if (fresh === null) {
        scheduleGridMutation({reload: true});
        liveUpdateLog("row-mutation.grid.row-gone", {mediaFileId: id});
        return;
    }
    if (held === null) {
        return;
    }
    if (carryGridFilterMatch(held, fresh) !== 0) {
        scheduleGridMutation({reload: true, flash: [id]});
        return;
    }
    if (grid.replaceRow(fresh)) {
        grid.store.set(id, {flashAt: performance.now()});
        liveUpdateLog("row-mutation.grid.row-replaced", {mediaFileId: id});
    }
}

/**
 * Carries the filter match from a held grid row to its fresh copy: no mark keeps the old
 * one, and a row that matched and comes back unmatched is marked as one that stopped
 * matching. Returns how the match count changed.
 *
 * @param {import("app/grid-blocks").GridRow} held
 * @param {import("app/grid-blocks").GridRow} fresh
 */
export function carryGridFilterMatch(held, fresh) {
    const before = held.attrs.filter_match;
    if (before === null || before === undefined) {
        return 0;
    }
    const after = fresh.attrs.filter_match;
    if (after === null || after === undefined) {
        fresh.attrs.filter_match = before;
        fresh.attrs.filter_stopped = held.attrs.filter_stopped;
    } else if (after === false && (before === true || held.attrs.filter_stopped)) {
        fresh.attrs.filter_stopped = true;
    }
    return (fresh.attrs.filter_match === true ? 1 : 0) - (before === true ? 1 : 0);
}

/**
 * The canvas grid's executor for `row.mutation`. The grid holds no row element to swap, so
 * a change in place fetches the row as JSON when it is on screen, and a change to which rows
 * exist reloads the visible blocks, keeping the reader's row in place. Selection, focus and
 * the lane move to a replacement file first.
 *
 * @param {string} action
 * @param {number} id
 * @param {number[]} ids
 * @param {number|null} oldId
 */
function executeGridMutation(action, id, ids, oldId) {
    let selectionChanged = false;
    // The rows a rename, a move or a trash marked at its launch are what this update is
    // about, so their marks settle on the fresh copies it brings.
    settleRows([id, ...ids, oldId]);
    switch (action) {
        case "replace":
            scheduleGridMutation({replace: [id]});
            break;
        case "replace_many":
            scheduleGridMutation({replace: ids});
            break;
        case "remove":
            selectionChanged = dropFromSelection(id);
            scheduleGridMutation({reload: true, gone: [id]});
            break;
        case "add_remove":
        case "add_remove_many": {
            const newIds = action === "add_remove" ? [id] : ids;
            if (oldId && newIds.length > 0) {
                gridPending.replacedBy.set(oldId, newIds[0]);
            }
            if (oldId) {
                transferRowLane(oldId, newIds);
                carryRowFocusToReplacement(oldId, newIds[0] ?? 0);
                selectionChanged = appState.selectedRowIds.has(oldId);
                carrySelectionToReplacement(oldId, newIds);
            }
            scheduleGridMutation({reload: true, flash: newIds, gone: oldId ? [oldId] : []});
            break;
        }
        case "insert":
            scheduleGridMutation({reload: true, inserted: true, flash: [id]});
            break;
        case "insert_many":
            scheduleGridMutation({reload: true, inserted: true, flash: ids});
            break;
        default:
            liveUpdateLog("row-mutation.unknown-action", {action}, "warn");
            return;
    }
    if (selectionChanged) {
        syncMasterCheckbox();
        updatePanelLayout();
    }
    liveUpdateLog("row-mutation.grid", {action, mediaFileId: id, ids, oldId, selectionChanged});
}

// Public entry point.

/**
 * Main entry point called by the mercure.js `row.mutation` event listener. The canvas grid
 * runs the change, and a page with no grid has no rows to change.
 *
 * @param {Object} data - Parsed SSE payload from a row.mutation event.
 * @param {string} data.action - One of the {@link RowAction} string values.
 * @param {number} data.media_file_id - Primary single target (0 for batch-only).
 * @param {number[]} data.media_file_ids - Batch IDs (empty for single-row).
 * @param {number|null} data.old_media_file_id - Old row ID (add_remove variants).
 */
export function handleRowMutation(data) {
    const action = String(data.action || "").trim();
    const id = Number(data.media_file_id) || 0;
    const ids = Array.isArray(data.media_file_ids)
        ? data.media_file_ids.map(Number).filter((n) => n > 0)
        : [];
    const oldId = data.old_media_file_id ? Number(data.old_media_file_id) : null;

    liveUpdateLog("row-mutation.received", {action, mediaFileId: id, ids, oldId});
    // An open dialog that counts files, such as Delete, reads its selection again.
    document.body.dispatchEvent(new CustomEvent("media-rows-changed", {bubbles: true}));

    // A row arriving under the scanning overlay would land behind it, so the table is
    // fetched whole instead, and that fetch carries the row.
    if (action !== "remove" && fetchTableIfScanningOverlayShown()) {
        liveUpdateLog("row-mutation.scanning-overlay-fetch", {action, mediaFileId: id});
        return;
    }

    if (getMediaGrid()) {
        executeGridMutation(action, id, ids, oldId);
    }
}

/**
 * Refreshes the held rows of the task result view on screen when the event belongs to the run
 * it shows. The row request carries the table's parameters, so a fresh row keeps its result
 * cells and comparison columns.
 *
 * @param {number|string|null|undefined} taskJobId
 * @param {Array<number|string>} mediaFileIds
 * @returns {number} how many held rows were queued for a refresh
 */
export function refreshActiveTaskResultRows(taskJobId, mediaFileIds) {
    const activeInput = /** @type {HTMLInputElement|null} */ (document.getElementById("task-result-job-id"));
    const activeJobId = String(activeInput?.value || "").trim();
    const eventJobId = String(taskJobId || "").trim();
    const grid = getMediaGrid();
    if (!grid || !activeJobId || !eventJobId || activeJobId !== eventJobId) {
        return 0;
    }

    let refreshed = 0;
    const uniqueIds = new Set(mediaFileIds.map(Number).filter((id) => id > 0));
    const {held} = gridRowIds(grid);
    uniqueIds.forEach((id) => {
        if (!held.has(String(id))) {
            return;
        }
        handleRowMutation({action: "replace", media_file_id: id});
        refreshed++;
    });

    return refreshed;
}
