/**
 * The changes a rename, a move or a trash makes to the canvas grid's rows at once, before
 * their task has run, as the table changes its own rows.
 *
 * A launch marks its rows in the grid's row store as pending: a moved or trashed row leaves
 * the rows the grid shows, and a renamed one draws under its new name. The grid draws both.
 * The server settles them. A live update that names a row, or the end of the task that marked
 * it, asks for the row again, and the fresh copy that arrives ends the mark: a row still in
 * the view shows as the server has it, and a row that left never arrives. A mark nothing
 * settles ends after a while, and the row then shows as the grid holds it.
 */

import {getMediaGrid, onMediaGrid} from "app/media-grid";
import {holdFocus, removeRows} from "app/grid-removal";

/** How long a settling mark waits for a fresh copy of its row before it ends anyway. */
const SETTLE_WAIT_MS = 60000;

/** How long a mark with no task to wait for lasts before it settles. */
const UNTRACKED_MS = 120000;

/** @typedef {import("app/media-grid").MediaGrid} MediaGrid */

/**
 * The rows each run marked, by run id, and the folders whose rows it removes, which a row
 * arriving under one is marked for too. `left` holds the folders the run took files from or
 * brought files to while their rows stayed, which the run's end lists again.
 *
 * @typedef {{keys: Set<string>, folders: Set<string>, left: Set<string>}} PendingRun
 * @type {Map<string, PendingRun>}
 */
const runs = new Map();

/** The marks the server has spoken for, by row key, with when it did. @type {Map<string, number>} */
const settling = new Map();

let sweepTimer = 0;
let installed = false;
let untracked = 0;

/** Binds the pending marks to every canvas grid the page builds. */
export function installGridPending() {
    if (installed) {
        return;
    }
    installed = true;
    onMediaGrid(bindGridPending);
}

/** Forgets every mark, between tests. The app does not call it. */
export function resetGridPendingForTests() {
    runs.clear();
    settling.clear();
    window.clearTimeout(sweepTimer);
    sweepTimer = 0;
    untracked = 0;
}

/**
 * A new grid holds the server's rows as they are now, so the marks of the grid before it go.
 *
 * @param {MediaGrid} grid
 */
export function bindGridPending(grid) {
    runs.clear();
    settling.clear();
    grid.onRows((rows) => onRowsArrive(grid, rows));
}

/**
 * Takes the rows of files a run moved or trashed out of the grid, and keeps the rows of the
 * folders they left until the run ends, because a folder's row shows how far the run is.
 * {@link settleRun} then takes out each folder the run emptied, and shows what it brought.
 *
 * @param {number | string} runId
 * @param {Iterable<number | string>} fileIds
 * @param {Iterable<string>} folders the folders files left or came to
 */
export function holdUntilRunEnds(runId, fileIds, folders) {
    const grid = getMediaGrid();
    if (grid === null) {
        return;
    }
    const run = runFor(runId);
    for (const folder of folders) {
        run.left.add(folder);
    }
    mark(grid, run, [...fileIds].map((id) => [String(id), {remove: true}]));
}

/**
 * Whether a run's changes wait for its end on this page, as {@link holdUntilRunEnds} set up.
 *
 * @param {number | string} runId
 */
export function runIsHeld(runId) {
    return (runs.get(String(runId))?.left.size ?? 0) > 0;
}

/** Ends the wait of every run whose changes wait, for a page that missed events. */
export function settleHeldRuns() {
    for (const runId of [...runs.keys()].filter(runIsHeld)) {
        settleRun(runId);
    }
}

/**
 * Takes moved or trashed rows out of the grid at once: these files, these folders and every
 * row under them, now and as their blocks arrive, until the run settles.
 *
 * @param {number | string} runId the task run that moves them, or 0 when the launch named none
 * @param {Array<number | string>} fileIds
 * @param {string[]} [folderPaths]
 */
export function pendRemoval(runId, fileIds, folderPaths = []) {
    const grid = getMediaGrid();
    if (grid === null || (fileIds.length === 0 && folderPaths.length === 0)) {
        return;
    }
    const run = runFor(runId);
    const folders = folderPaths.map((path) => String(path).replace(/\/+$/, "")).filter((path) => path !== "");
    folders.forEach((path) => run.folders.add(path));
    /** @type {Array<[string, {remove: boolean}]>} */
    const changes = fileIds.map((id) => [String(id), {remove: true}]);
    for (const path of folders) {
        changes.push([path, {remove: true}]);
    }
    if (folders.length > 0) {
        for (const row of grid.heldRows()) {
            if (isUnder(row, folders)) {
                changes.push([String(row.id), {remove: true}]);
            }
        }
    }
    mark(grid, run, changes);
}

/**
 * Draws a renamed file or folder under its new name at once, until the run settles.
 *
 * @param {number | string} runId
 * @param {number | string} key a file id, or a folder's path
 * @param {string} name
 */
export function pendRename(runId, key, name) {
    const grid = getMediaGrid();
    if (grid === null || name === "") {
        return;
    }
    mark(grid, runFor(runId), [[String(key), {name}]]);
}

/**
 * Settles the marks of rows a live update names: the grid asks for them again, and the fresh
 * copies end the marks.
 *
 * @param {Iterable<number | string | null | undefined>} ids
 */
export function settleRows(ids) {
    const grid = getMediaGrid();
    if (grid === null || !(grid.pending?.size > 0)) {
        return;
    }
    /** @type {string[]} */
    const named = [];
    for (const id of ids) {
        const key = id === null || id === undefined ? "" : String(id);
        if (key !== "" && grid.pending?.has(key)) {
            named.push(key);
        }
    }
    if (named.length > 0) {
        startSettling(named);
        grid.refreshRows(named);
    }
}

/**
 * Settles every mark a run made once the run ends, whichever way it ended, and stops marking
 * rows that arrive under its folders. A paged grid fetches its visible rows again, and a list
 * grid's holder lists the marked rows' folders again.
 *
 * @param {number | string} runId
 */
export function settleRun(runId) {
    const run = runs.get(String(runId));
    const grid = getMediaGrid();
    if (!run) {
        return;
    }
    runs.delete(String(runId));
    if (grid === null) {
        return;
    }
    const keys = [...run.keys].filter((key) => grid.pending?.has(key));
    if (keys.length > 0 || run.left.size > 0) {
        startSettling(keys);
        removeRows(grid, {files: keys, folders: new Set([...run.left, ...run.folders])});
    }
}

/**
 * @param {number | string} runId
 */
function runFor(runId) {
    const key = String(runId || "") === "0" || String(runId || "") === "" ? "untracked:" + String(++untracked) : String(runId);
    let run = runs.get(key);
    if (!run) {
        run = {keys: new Set(), folders: new Set(), left: new Set()};
        runs.set(key, run);
        if (key.startsWith("untracked:")) {
            // With no run to wait for, the marks settle on their own after a while.
            window.setTimeout(() => settleRun(key), UNTRACKED_MS);
        }
    }
    return run;
}

/**
 * @param {MediaGrid} grid
 * @param {{keys: Set<string>}} run
 * @param {Array<[string, {remove?: boolean, name?: string}]>} changes
 */
function mark(grid, run, changes) {
    const going = new Set(changes.filter(([, change]) => change.remove).map(([key]) => key));
    const handOn = holdFocus(grid, going);
    for (const [key] of changes) {
        run.keys.add(key);
        settling.delete(key);
    }
    grid.setPending(changes);
    handOn((id) => !going.has(id));
}

/**
 * Ends the marks of rows that arrived fresh after the server spoke for them, and marks rows
 * arriving under a folder a run is moving.
 *
 * @param {MediaGrid} grid
 * @param {import("app/grid-blocks").GridRow[]} rows
 */
function onRowsArrive(grid, rows) {
    if (settling.size === 0 && runs.size === 0) {
        return;
    }
    /** @type {Array<[string, {remove: boolean} | null]>} */
    const changes = [];
    /** @type {Array<[{keys: Set<string>}, string]>} */
    const marked = [];
    for (const row of rows) {
        const key = String(row.id);
        if (settling.has(key)) {
            settling.delete(key);
            changes.push([key, null]);
            continue;
        }
        for (const run of runs.values()) {
            if (run.folders.size > 0 && !grid.pending?.has(key) && isUnder(row, [...run.folders])) {
                changes.push([key, {remove: true}]);
                marked.push([run, key]);
                break;
            }
        }
    }
    marked.forEach(([run, key]) => run.keys.add(key));
    if (changes.length > 0) {
        grid.setPending(changes);
    }
}

/**
 * @param {string[]} keys
 */
function startSettling(keys) {
    const now = performance.now();
    keys.forEach((key) => settling.set(key, now));
    if (sweepTimer === 0) {
        sweepTimer = window.setTimeout(sweep, SETTLE_WAIT_MS);
    }
}

/** Ends the settling marks no fresh copy has ended in time, and shows those rows as held. */
function sweep() {
    sweepTimer = 0;
    const grid = getMediaGrid();
    const due = performance.now() - SETTLE_WAIT_MS;
    /** @type {Array<[string, null]>} */
    const changes = [];
    for (const [key, since] of settling) {
        if (since <= due) {
            settling.delete(key);
            changes.push([key, null]);
        }
    }
    if (grid !== null && changes.length > 0) {
        grid.setPending(changes);
    }
    if (settling.size > 0) {
        sweepTimer = window.setTimeout(sweep, SETTLE_WAIT_MS);
    }
}

/**
 * Whether a row is a folder a run moves or sits under one: a file by its path, a folder by
 * its own.
 *
 * @param {import("app/grid-blocks").GridRow} row
 * @param {string[]} folders
 */
function isUnder(row, folders) {
    const path = String(row.kind === "folder" ? row.attrs.path ?? row.id : row.attrs.file_path ?? "").replace(/\/+$/, "");
    return path !== "" && folders.some((folder) => path === folder || path.startsWith(folder + "/"));
}
