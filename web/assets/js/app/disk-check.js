/**
 * Check Files on Disk for the canvas grid: the status lane of a file that is missing from disk
 * or changed since the scan, and the Missing badge of a folder that is gone.
 *
 * A block of rows arrives with no disk status, so scrolling never waits on a share. Once
 * scrolling has rested for REST_MS, one request asks the server about the rows in view and a
 * margin of MARGIN_ROWS on either side, and the lane fills in when it answers. A tab has at most
 * one check out. A check runs to its end when the reader scrolls away or the grid is rebuilt,
 * because the server asks the share either way, and every answer is kept for the row it belongs
 * to. A row scrolled back into view then asks nothing, and a row whose record a scan changed is
 * asked again. An answer lasts ANSWER_LIFE_MS, after which its row is asked again at the next
 * rest that shows it, and a scan that finishes drops every answer, so a share that comes back or
 * a folder deleted outside the app reads true again. A row keeps its mark until the new answer
 * comes. When a check answers, the next asks only about the rows in view that still have no
 * answer. A row the share did not answer in time is asked again once the reader scrolls and
 * stops. The server queues Auto-Scan Folders with Changed Files from the same answers. Nothing
 * polls.
 */

import {onMediaGrid} from "app/media-grid";
import {requestJson} from "app/json-request";
import {createLogger} from "app/debug";
import {dom} from "app/dom";

const log = createLogger("disk-check", "Check Files on Disk requests for the rows in view");

/** How long scrolling rests before the rows in view are checked, in milliseconds. */
export const REST_MS = 300;

/** The rows above and below the view a check covers too. */
export const MARGIN_ROWS = 10;

/**
 * How long a check may stay out before the tab stops waiting for it, in milliseconds. The server
 * answers within its patience of a second, so a check out this long lost its connection, and
 * giving up lets the next one go.
 */
export const LOST_CHECK_MS = 15000;

/** The most answers kept, past which the oldest go. A screen of rows is a few dozen. */
const KEPT_ANSWERS = 20000;

/** How long an answer stands before its row is asked again, in milliseconds. */
export const ANSWER_LIFE_MS = 10 * 60 * 1000;

/** The server's answer for a file or a folder. */
const MISSING = "missing";
const STALE = "stale";

/** @typedef {import("app/media-grid").MediaGrid} MediaGrid */
/** @typedef {import("app/grid-blocks").GridRow} GridRow */

/** The disk's answer about each row and when it came, by rowKey(). @type {Map<string, {state: string, at: number}>} */
const answers = new Map();

/** The badge a missing folder's cell takes, which the server sends with its answers. */
let folderMissingBadgeHtml = "";

/** Whether a check is out. A tab sends the next one only once it answers. */
let checkOut = false;

/** The grid the page shows, which a check that answers marks and asks about next. @type {MediaGrid | null} */
let shownGrid = null;

/** How many scrolls the page has seen, so a check knows whether the reader scrolled while it was out. */
let scrolls = 0;

/** How many scans have finished, so a check knows whether one did while it was out. */
let finishedScans = 0;

/** The rows a check asked about and the disk did not answer, which wait for the next scroll. */
const unansweredSinceScroll = new Set();

let restTimer = 0;
let installed = false;

/** Binds Check Files on Disk to every canvas grid the page builds. */
export function installDiskCheck() {
    if (installed) {
        return;
    }
    installed = true;
    onMediaGrid(bindDiskCheck);
    document.body.addEventListener("scan-state-changed", (event) => {
        if (/** @type {CustomEvent} */ (event).detail?.finished === true) {
            forgetAnswers();
        }
    });
    // A scan that finished while live updates were down sent its push to nobody.
    document.body.addEventListener("live-updates-opened", () => {
        if (answers.size > 0) {
            forgetAnswers();
        }
    });
}

/**
 * Drops every kept answer once a scan finishes, because the push names no folders and the scan
 * may have changed what any row's answer stood on. The rows in view are asked again at the next
 * rest, and each other row when it shows. A check out meanwhile asked before the scan finished,
 * so its answers mark their rows and are asked again too.
 */
export function forgetAnswers() {
    finishedScans += 1;
    answers.clear();
    unansweredSinceScroll.clear();
    const shown = shownGrid;
    if (shown && !shown.signal.aborted && checking()) {
        scheduleCheck(shown);
    }
}

/**
 * The answer kept for a row, or undefined.
 *
 * @param {string} key
 * @returns {string | undefined}
 */
function answerFor(key) {
    return key === "" ? undefined : answers.get(key)?.state;
}

/**
 * Whether a row has an answer young enough that a check need not ask about it.
 *
 * @param {string} key
 * @returns {boolean}
 */
function answeredRecently(key) {
    const kept = answers.get(key);
    return kept !== undefined && performance.now() - kept.at < ANSWER_LIFE_MS;
}

/** Forgets every answer and the check out, between tests. The app does not call it. */
export function resetDiskCheckForTests() {
    window.clearTimeout(restTimer);
    answers.clear();
    unansweredSinceScroll.clear();
    folderMissingBadgeHtml = "";
    checkOut = false;
    shownGrid = null;
    scrolls = 0;
    finishedScans = 0;
}

/** Whether Check Files on Disk is on for the table the page shows. */
function checking() {
    return dom.tableWrapper()?.dataset.checkFile === "1";
}

/**
 * @param {MediaGrid} grid
 */
export function bindDiskCheck(grid) {
    window.clearTimeout(restTimer);
    shownGrid = grid;
    // A new grid, after a filter, a sort or a view change, may show rows the last check left
    // unanswered and may not scroll at all, so its first rest asks about them again.
    unansweredSinceScroll.clear();
    if (!checking()) {
        answers.clear();
        return;
    }
    grid.onRows((rows) => markRows(grid, rows));
    // A live update replaces a row with the server's copy, which carries no disk status, and
    // its answer is kept, so no check asks again. The copy takes the answer before it draws.
    grid.onReplace(markReplaced);
    grid.onSettle(() => scheduleCheck(grid));
    grid.shell.addEventListener("scroll", () => {
        window.clearTimeout(restTimer);
        scrolls += 1;
        unansweredSinceScroll.clear();
    }, {passive: true, signal: grid.signal});
    grid.signal.addEventListener("abort", () => {
        window.clearTimeout(restTimer);
        if (shownGrid === grid) {
            shownGrid = null;
        }
    }, {once: true});
    markRows(grid, [...grid.heldRows()]);
}

/**
 * The key a row's answer is kept under, or "" for a row the disk is not asked about. A file's
 * key carries its path and what the scan recorded, so a renamed or rescanned file is asked again.
 *
 * @param {GridRow} row
 * @returns {string}
 */
export function rowKey(row) {
    if (row.kind === "file") {
        if (row.attrs.placeholder || !(Number(row.id) > 0) || !row.attrs.file_path) {
            return "";
        }
        return "f\u0000" + row.id + "\u0000" + row.attrs.file_path + "\u0000" + (row.attrs.disk_record ?? "");
    }
    if (row.kind === "folder") {
        // A title kept as one loose file has no folder to ask about.
        // A folder the server drew as missing is not asked about. One this module marked is,
        // so a folder that comes back loses its badge.
        const path = String(row.attrs.path ?? "");
        return path === "" || path === "Unknown" || row.attrs.loose || (row.attrs.missing && !row.attrs.disk_missing) ? "" : "d\u0000" + path;
    }
    return "";
}

/**
 * Checks the rows in view once scrolling has rested for REST_MS.
 *
 * @param {MediaGrid} grid
 */
function scheduleCheck(grid) {
    window.clearTimeout(restTimer);
    if (grid.signal.aborted || !checking()) {
        return;
    }
    const wait = Math.max(0, grid.lastScrollAt + REST_MS - performance.now());
    restTimer = window.setTimeout(() => {
        void checkView(grid);
    }, wait);
}

/**
 * Asks the server about the rows in view and the margin that have no answer yet, and keeps its
 * answers. It marks the grid the page shows when the server answers, which may be a newer one.
 *
 * @param {MediaGrid} grid
 */
export async function checkView(grid) {
    // The check out asks about rows of its own, and when it answers the rows in view that still
    // have no answer are asked, so a tab never has two out.
    if (checkOut || grid.signal.aborted || !checking()) {
        return;
    }
    const {first, count} = grid.visibleRange();
    /** @type {Map<string, string>} */
    const asked = new Map();
    /** @type {number[]} */
    const files = [];
    /** @type {string[]} */
    const folders = [];
    for (let index = Math.max(0, first - MARGIN_ROWS); index < first + count + MARGIN_ROWS; index++) {
        const row = grid.rowAt(index);
        const key = row ? rowKey(row) : "";
        if (!row || key === "" || answeredRecently(key) || unansweredSinceScroll.has(key)) {
            continue;
        }
        const answerKey = row.kind === "file" ? "f" + row.id : "d" + row.attrs.path;
        if (asked.has(answerKey)) {
            continue;
        }
        asked.set(answerKey, key);
        if (row.kind === "file") {
            files.push(Number(row.id));
        } else {
            folders.push(String(row.attrs.path));
        }
    }
    if (files.length === 0 && folders.length === 0) {
        return;
    }

    checkOut = true;
    const sentAtScroll = scrolls;
    const sentAtScan = finishedScans;
    const started = performance.now();
    const lost = new AbortController();
    const lostTimer = window.setTimeout(() => lost.abort(), LOST_CHECK_MS);
    log.debug("Check started", {files: files.length, folders: folders.length});
    const result = await requestJson("/ui/media/disk-check", {json: {files, folders}, signal: lost.signal});
    window.clearTimeout(lostTimer);
    checkOut = false;
    const scrolled = scrolls !== sentAtScroll;
    const scanFinished = finishedScans !== sentAtScan;
    if (!result.ok) {
        log.warning(lost.signal.aborted ? "Check lost" : "Check failed", {status: result.status, message: result.message});
        return;
    }
    const data = result.data?.data ?? {};
    folderMissingBadgeHtml = String(data.folder_missing_badge_html ?? folderMissingBadgeHtml);
    let answered = 0;
    for (const [id, state] of Object.entries(data.files ?? {})) {
        answered += keep(asked.get("f" + id), String(state), scanFinished);
    }
    for (const [path, state] of Object.entries(data.folders ?? {})) {
        answered += keep(asked.get("d" + path), String(state), scanFinished);
    }
    // A row the share did not answer waits for the next scroll, or a slow share would be asked
    // again on every answer. A scroll while the check was out already counts as that scroll, and
    // a scan that finished meanwhile has every row asked again.
    if (!scrolled && !scanFinished) {
        for (const key of asked.values()) {
            if (!answeredRecently(key)) {
                unansweredSinceScroll.add(key);
            }
        }
    }
    log.debug("Check answered", {asked: asked.size, answered, scrolled, ms: Math.round(performance.now() - started)});
    const shown = shownGrid;
    if (shown && !shown.signal.aborted && checking()) {
        markRows(shown, [...shown.heldRows()]);
        scheduleCheck(shown);
    }
}

/**
 * Keeps one answer, and the oldest goes once KEPT_ANSWERS are kept.
 *
 * @param {string | undefined} key
 * @param {string} state
 * @param {boolean} askAgain whether its row is asked about again at the next rest that shows it
 * @returns {number} 1 when it was kept
 */
function keep(key, state, askAgain) {
    if (key === undefined) {
        return 0;
    }
    answers.delete(key);
    answers.set(key, {state, at: askAgain ? -Infinity : performance.now()});
    if (answers.size > KEPT_ANSWERS) {
        const oldest = answers.keys().next().value;
        if (oldest !== undefined) {
            answers.delete(oldest);
        }
    }
    return 1;
}

/**
 * Marks the rows with the answers kept for them: a file's lane as missing or changed, and a
 * missing folder's cell with the Missing badge.
 *
 * @param {MediaGrid} grid
 * @param {GridRow[]} rows
 */
export function markRows(grid, rows) {
    let changed = false;
    for (const row of rows) {
        const state = answerFor(rowKey(row));
        if (state === undefined) {
            continue;
        }
        if (row.kind === "file") {
            const missing = state === MISSING;
            const stale = state === STALE;
            if (Boolean(row.attrs.missing) !== missing || Boolean(row.attrs.stale) !== stale) {
                row.attrs.missing = missing;
                row.attrs.stale = stale;
                changed = true;
            }
            continue;
        }
        const marked = folderMarked(row, state);
        if (marked !== row) {
            changed = grid.replaceRow(marked) || changed;
        }
    }
    if (changed) {
        grid.invalidate();
    }
}

/**
 * A folder row as its answer draws it: a new row with the Missing badge for a folder that is
 * gone, a new row without the badge this module added for one that is back, and the same row
 * when nothing changes. A row is replaced rather than changed, because the grid caches a cell's
 * layout by the row.
 *
 * @param {GridRow} row
 * @param {string} state
 * @returns {GridRow}
 */
function folderMarked(row, state) {
    const [cell = "", ...rest] = row.cells;
    if (state === MISSING && !row.attrs.disk_missing && folderMissingBadgeHtml !== "") {
        return {...row, attrs: {...row.attrs, missing: true, disk_missing: true}, cells: [cell + folderMissingBadgeHtml, ...rest]};
    }
    if (state !== MISSING && row.attrs.disk_missing) {
        const bare = cell.endsWith(folderMissingBadgeHtml) ? cell.slice(0, cell.length - folderMissingBadgeHtml.length) : cell;
        return {...row, attrs: {...row.attrs, missing: false, disk_missing: false}, cells: [bare, ...rest]};
    }
    return row;
}

/**
 * Marks a row the grid is about to put in place of a held one with the answer kept for it. The
 * row is not drawn yet, so it is marked where it is.
 *
 * @param {GridRow} row
 */
function markReplaced(row) {
    const state = answerFor(rowKey(row));
    if (state === undefined) {
        return;
    }
    if (row.kind === "file") {
        row.attrs.missing = state === MISSING;
        row.attrs.stale = state === STALE;
        return;
    }
    const marked = folderMarked(row, state);
    row.attrs = marked.attrs;
    row.cells = marked.cells;
}
