import {createLogger} from "app/debug";
import {liveUpdateLog} from "app/core";
import {getTaskDefByKey} from "app/task-picker";
import {taskLogUrl} from "app/task-log";
import {trackFolderTaskJob} from "app/folder-task-totals";
import {getMediaGrid, onMediaGrid} from "app/media-grid";
import {openMenu} from "app/menu-controller";
import {emptyLineHtml} from "app/empty-state";
import {requestJson} from "app/json-request";

const log = createLogger("row-status", "Row fetch and sidebar response failures");

/**
 * The status lane of a media file row: its task transitions, the job it tracks, and the
 * lane's hover text.
 *
 * A row reaches these functions as a `GridLaneRow`, which reads and writes attribute names
 * against the canvas grid's row store: the task state as `data-row-status`,
 * `data-task-job-id`, `data-task-label`, `data-task-icon` and `data-task-reason`, and the server's facts about
 * the file as `data-placeholder`, `data-deleted`, `data-stale` and `data-filter-match`, read
 * from the row the grid holds. The grid draws the lane, its task label and its chip from the
 * store with row-status.css's styles.
 *
 * A status belongs to the run that reported it, so every change names its run and an event that
 * names none changes nothing. Within one run a status only moves forward, which
 * `canApplyRowStatusTransition` decides, so a late event cannot put a finished row back into
 * a running state. Another run takes the row over, and a run that ends with no result for the
 * file gives back the result the row showed before it.
 */

/**
 * @typedef {import("app/media-grid").MediaGrid} MediaGrid
 * @typedef {import("app/grid-blocks").GridRow} GridRow
 * @typedef {GridLaneRow} LaneRow
 */

/** The task attributes a grid row keeps in the row store, by the store key that holds each. */
const GRID_TASK_KEYS = /** @type {Record<string, "lane" | "taskJobId" | "taskLabel" | "taskIcon" | "taskReason">} */ (Object.freeze({
    "data-row-status": "lane", "data-task-job-id": "taskJobId", "data-task-label": "taskLabel", "data-task-icon": "taskIcon", "data-task-reason": "taskReason",
}));

/**
 * A file row of the canvas grid, read and written through attribute names. Its task
 * state lives in the grid's row store, keyed by the file id, and the server's facts about the
 * file come from the row the grid holds, when it holds it.
 */
class GridLaneRow {
    /**
     * @param {MediaGrid} grid
     * @param {string} id the file id
     * @param {GridRow | null} [row] the held row, when the caller has it
     */
    constructor(grid, id, row = null) {
        this.grid = grid;
        this.id = id;
        /** @type {GridRow | null | undefined} */
        this.held = row ?? undefined;
    }

    /** The row the grid holds for this file, or null. */
    row() {
        if (this.held === undefined) {
            const index = this.grid.indexOfId(this.id);
            this.held = index >= 0 ? this.grid.rowAt(index) : null;
        }
        return this.held;
    }

    /**
     * @param {string} name
     * @returns {string | null}
     */
    getAttribute(name) {
        if (name === "data-row-id") {
            return this.id;
        }
        const key = GRID_TASK_KEYS[name];
        if (key) {
            const value = this.grid.store.get(this.id)[key];
            return value === undefined ? null : String(value);
        }
        const attrs = this.row()?.attrs;
        if (!attrs) {
            return null;
        }
        switch (name) {
            case "data-file-path":
                return String(attrs.file_path ?? "") || null;
            case "data-placeholder":
                return attrs.placeholder ? "1" : null;
            case "data-deleted":
                return attrs.missing ? "1" : null;
            case "data-stale":
                return attrs.stale ? "1" : null;
            case "data-filter-match":
                return attrs.filter_stopped ? FILTER_MATCH_STOPPED : attrs.filter_match === true ? "1" : attrs.filter_match === false ? "0" : null;
            default:
                return null;
        }
    }

    /**
     * @param {string} name
     * @param {string} value
     */
    setAttribute(name, value) {
        const key = GRID_TASK_KEYS[name];
        if (key) {
            this.grid.store.set(this.id, {[key]: String(value)});
        }
    }

    /** @param {string} name */
    removeAttribute(name) {
        const key = GRID_TASK_KEYS[name];
        if (key) {
            this.grid.store.set(this.id, {[key]: undefined});
        }
    }

    /** @param {string} name */
    hasAttribute(name) {
        return this.getAttribute(name) !== null;
    }
}

/**
 * Whether a value is a row the lane functions work on.
 *
 * @param {unknown} row
 * @returns {row is LaneRow}
 */
function isLaneRow(row) {
    return row instanceof GridLaneRow;
}

/**
 * The lane row of one file: its row in the canvas grid's store, which takes state whether or
 * not the grid holds the row yet. A page with no grid has none.
 *
 * @param {number | string} fileId
 * @returns {LaneRow | null}
 */
function laneRowForFile(fileId) {
    const id = Number(fileId);
    if (!Number.isFinite(id) || id <= 0) {
        return null;
    }
    const grid = getMediaGrid();
    return grid ? new GridLaneRow(grid, String(id)) : null;
}

/**
 * The lane rows of a store's rows whose state passes a test, in table order, with the rows the
 * grid does not hold last.
 *
 * @param {(state: import("app/grid-store").RowState) => boolean} test
 * @returns {GridLaneRow[]}
 */
function gridLaneRowsWhere(test) {
    const grid = getMediaGrid();
    if (!grid) {
        return [];
    }
    /** @type {{row: GridLaneRow, index: number}[]} */
    const found = [];
    for (const [id, state] of grid.store.entries()) {
        if (test(state)) {
            const index = grid.indexOfId(id);
            found.push({row: new GridLaneRow(grid, id), index: index < 0 ? Number.MAX_SAFE_INTEGER : index});
        }
    }
    return found.sort((left, right) => left.index - right.index).map(({row}) => row);
}

/**
 * Every lane row a run has tagged, in table order.
 *
 * @param {string} taskJobId
 * @returns {LaneRow[]}
 */
function laneRowsForJob(taskJobId) {
    const jobId = String(taskJobId || "");
    if (jobId === "") {
        return [];
    }
    return gridLaneRowsWhere((state) => state.taskJobId === jobId);
}

/**
 * The lane states, highest first. The lane draws the first that applies, and its hover text
 * lists every one in this order. `App\Web\Presenters\RowLaneState` and row-status.css keep the
 * same list, and RowLaneStateTest holds the three to it.
 */
const LANE_STATES = Object.freeze(["failed", "running", "queued", "awaiting-scan", "missing", "deferred", "blocked", "updated", "unchanged", "match", "stale"]);

/** The lane state each task status draws. */
const LANE_STATE_BY_ROW_STATUS = /** @type {Record<string, string>} */ (Object.freeze({
    failed: "failed", scanning: "running", queued: "queued", deferred: "deferred", blocked: "blocked", completed: "updated", updated: "updated", unchanged: "unchanged", skipped: "unchanged", "no-op": "unchanged",
}));

/**
 * The lane state a task status draws, or null for one that draws none.
 *
 * @param {string} status
 * @returns {string | null}
 */
function laneStateOfStatus(status) {
    return LANE_STATE_BY_ROW_STATUS[status] ?? null;
}

/**
 * The row attribute and the hover text of each state the server knows, which
 * RowLaneState::serverHoverText() writes on the server too.
 * @type {Record<string, {attribute: string, text: string}>}
 */
const SERVER_LANE_STATES = {
    "awaiting-scan": {attribute: "data-placeholder", text: "Awaiting scan. The file is on disk and not in the library yet."},
    missing: {attribute: "data-deleted", text: "Missing from disk. The file is not at its path."},
    stale: {attribute: "data-stale", text: "Changed since the scan. The file on disk differs from what the scan recorded."},
};

/** The hover text of a match in an Also Show mode mode, which RowLaneState::Match writes too. */
const MATCH_TEXT = "Matches the filter.";

/**
 * Why a row the filter does not match is in the table, by the table's Additional files. The
 * server writes the same text through RowLaneState::nonMatchText().
 * @type {Record<string, string>}
 */
const NON_MATCH_TEXT = {
    folder: "Shown with matching files from the same folder.",
    title: "Shown with matching files for the same title.",
};

/** The hover text of a row that matched when the table loaded and no longer does. */
const STOPPED_MATCHING_TEXT = "No longer matches the filter. It changed after the table loaded.";

/**
 * The `data-filter-match` value a row takes when a live update finds that it no longer
 * matches. The server writes "1" and "0", and only the browser knows a row matched before.
 */
const FILTER_MATCH_STOPPED = "stopped";

/**
 * The sentence for each task status, given the task's name and what the run says it did to the
 * file, or "" when it says nothing.
 * @type {Record<string, (task: string, reason: string) => string>}
 */
const TASK_STATUS_TEXT = {
    unchanged: (task, reason) => reason === "" ? `${task} left this file unchanged.` : `${task} left this file unchanged: ${reason}.`,
    blocked: (task, reason) => reason === "" ? `Blocked. ${task} could not change this file.` : `Blocked. ${task} could not change this file: ${reason}.`,
    deferred: (task, reason) => reason === "" ? `${task} put off this file because another program was using it.` : `${task} did not change this file: ${reason}.`,
    failed: (task, reason) => reason === "" ? `${task} failed on this file.` : `${task} failed on this file: ${reason}.`,
    scanning: (task) => `${task} is running on this file.`,
    queued: (task) => `${task} is waiting to run on this file.`,
    completed: (task, reason) => reason === "" ? `${task} finished on this file.` : `${task}: ${reason}.`,
    updated: (task, reason) => reason === "" ? `${task} updated this file.` : `${task}: ${reason}.`,
};
TASK_STATUS_TEXT.skipped = TASK_STATUS_TEXT.unchanged;
TASK_STATUS_TEXT["no-op"] = TASK_STATUS_TEXT.unchanged;

/**
 * The Also Show mode the table's rows were loaded in, or "" for Matching files. The server
 * writes it on the table shell only while a filter narrows the table.
 * @returns {string}
 */
function tableAdditionalFiles() {
    const shell = document.querySelector("#media-table-wrapper .virtual-table-shell");
    return shell instanceof HTMLElement ? String(shell.dataset.additionalFiles || "") : "";
}

/** @param {LaneRow} row */
function rowStatusOf(row) {
    return String(row.getAttribute("data-row-status") || "idle").toLowerCase();
}

/**
 * The lane states that apply to a row, highest first.
 * @param {LaneRow} row
 * @returns {string[]}
 */
function laneStatesOf(row) {
    const states = new Set();
    const taskState = LANE_STATE_BY_ROW_STATUS[rowStatusOf(row)];
    if (taskState) {
        states.add(taskState);
    }
    for (const [state, {attribute}] of Object.entries(SERVER_LANE_STATES)) {
        if (row.getAttribute(attribute) === "1") {
            states.add(state);
        }
    }
    if (row.getAttribute("data-filter-match") === "1" && tableAdditionalFiles() !== "") {
        states.add("match");
    }
    return LANE_STATES.filter((state) => states.has(state));
}

/**
 * Why a row the filter does not match is in the table, or "" for a match or a row no filter
 * judges. A Matching files table holds such a row only after a live update.
 * @param {LaneRow} row
 * @returns {string}
 */
function nonMatchText(row) {
    const mark = row.getAttribute("data-filter-match");
    if (mark === FILTER_MATCH_STOPPED) {
        return STOPPED_MATCHING_TEXT;
    }
    if (mark !== "0") {
        return "";
    }
    return NON_MATCH_TEXT[tableAdditionalFiles()] || STOPPED_MATCHING_TEXT;
}

/**
 * The lane's hover text: one line per state that applies, highest first.
 * @param {LaneRow} row
 * @returns {string}
 */
function laneTooltipText(row) {
    const lines = laneStatesOf(row).map((state) => {
        const serverState = SERVER_LANE_STATES[state];
        if (serverState) {
            return serverState.text;
        }
        if (state === "match") {
            return MATCH_TEXT;
        }
        const task = row.getAttribute("data-task-label") || "A task";
        const sentence = TASK_STATUS_TEXT[rowStatusOf(row)](task, row.getAttribute("data-task-reason") || "");
        return row.hasAttribute("data-task-job-id") ? sentence + " Select to see what the task did." : sentence;
    });
    const reason = nonMatchText(row);
    if (reason !== "") {
        lines.push(reason);
    }
    return lines.join("\n");
}

// The task state of each file whose row the page has drawn, keyed by the row's file id. The
// server renders every row idle, so a row drawn anew takes its state from here.
// The map keeps insertion order, and the oldest entry goes first past the cap, so a run over
// many thousands of files keeps the files it reached last.
const LANE_STORE_MAX_FILES = 20000;

/** @typedef {{status: string, jobId: string, label: string, icon: string, reason: string}} LaneRecord */

/** @type {Map<string, LaneRecord>} */
const laneStateByFileId = new Map();

/**
 * The result each file showed before the run that has its row now.
 * @type {Map<string, LaneRecord>}
 */
const priorResultByFileId = new Map();

/** The task state a grid row keeps in the row store, every key cleared. */
const GRID_LANE_CLEARED = Object.freeze({
    lane: undefined, taskJobId: undefined, taskLabel: undefined, taskIcon: undefined, taskReason: undefined, laneIcon: undefined, laneLabel: undefined, laneLabelAt: undefined, laneLabelMs: undefined,
});

/**
 * Drops the files recorded longest ago past the cap, and their task state in the grid's row
 * store with them, so a run over many thousands of files keeps the store bounded too.
 */
function trimLaneStates() {
    const grid = getMediaGrid();
    while (laneStateByFileId.size > LANE_STORE_MAX_FILES) {
        const oldest = /** @type {string} */ (laneStateByFileId.keys().next().value);
        laneStateByFileId.delete(oldest);
        priorResultByFileId.delete(oldest);
        grid?.store.set(oldest, GRID_LANE_CLEARED);
    }
}

/**
 * Records a row's task state for its file, or forgets it once the row is idle.
 * @param {LaneRow} row
 */
function rememberRowLane(row) {
    const fileId = row.getAttribute("data-row-id") || "";
    if (fileId === "" || fileId === "0") {
        return;
    }
    laneStateByFileId.delete(fileId);
    const record = laneRecordOf(row);
    if (record.status === "") {
        return;
    }
    laneStateByFileId.set(fileId, record);
    trimLaneStates();
}

/**
 * A row's task state, as the page's records keep it.
 * @param {LaneRow} row
 * @returns {LaneRecord}
 */
function laneRecordOf(row) {
    return {
        status: row.getAttribute("data-row-status") || "", jobId: row.getAttribute("data-task-job-id") || "", label: row.getAttribute("data-task-label") || "", icon: row.getAttribute("data-task-icon") || "", reason: row.getAttribute("data-task-reason") || "",
    };
}

/**
 * Writes a whole task state to a row, with an empty value clearing its attribute.
 * @param {LaneRow} row
 * @param {LaneRecord} record
 */
function setLaneRecord(row, record) {
    for (const [name, value] of [["data-row-status", record.status], ["data-task-job-id", record.jobId], ["data-task-label", record.label], ["data-task-icon", record.icon], ["data-task-reason", record.reason]]) {
        if (value === "") {
            row.removeAttribute(name);
        } else {
            row.setAttribute(name, value);
        }
    }
    renderRowLane(row);
}

/**
 * Carries a file's recorded task result to the successor rows a mutation replaces it with.
 * @param {number} oldId
 * @param {number[]} newIds
 */
function transferRowLane(oldId, newIds) {
    const stored = laneStateByFileId.get(String(oldId));
    if (!stored) {
        return;
    }
    const prior = priorResultByFileId.get(String(oldId));
    for (const id of newIds) {
        laneStateByFileId.set(String(id), {...stored});
        if (prior) {
            priorResultByFileId.set(String(id), {...prior});
        }
    }
    trimLaneStates();
    const grid = getMediaGrid();
    if (grid) {
        restoreGridLanes(grid, newIds.map(String));
    }
}

/**
 * Gives a grid's rows the task state their files had, from the record the page keeps across
 * table swaps. A new grid's store starts empty, and the grid draws the lane from it.
 *
 * @param {MediaGrid} grid
 * @param {Iterable<string>} [fileIds] the files to restore, or every recorded file
 */
function restoreGridLanes(grid, fileIds = laneStateByFileId.keys()) {
    for (const id of [...fileIds]) {
        const stored = laneStateByFileId.get(id);
        if (!stored || grid.store.get(id).lane) {
            continue;
        }
        grid.store.set(id, {
            lane: stored.status,
            taskJobId: stored.jobId || undefined,
            taskLabel: stored.label || undefined,
            taskIcon: stored.icon || undefined,
            taskReason: stored.reason || undefined,
            laneIcon: chipIconOf(stored) || undefined,
            laneLabel: chipTextOf(stored) || undefined,
        });
    }
}

/**
 * What a row's chip says when it opens: what the run did to the file once it has, and the task's
 * name until then. A row with no task state says nothing.
 * @param {LaneRecord} record
 * @returns {string}
 */
function chipTextOf(record) {
    if (!LANE_STATE_BY_ROW_STATUS[record.status]) {
        return "";
    }
    return (TERMINAL_ROW_STATUSES.has(record.status) ? record.reason : "") || record.label;
}

/**
 * The icon a row's chip shows in place of its state's glyph: the run's own task's, in every state
 * a task draws, so a chip always says which task it is and its fill says where the task stands.
 * The state's glyph shows only while the page does not know the task's icon.
 * @param {LaneRecord} record
 * @returns {string}
 */
function chipIconOf(record) {
    return LANE_STATE_BY_ROW_STATUS[record.status] ? record.icon : "";
}

/**
 * Keeps what the row's chip shows and says in the store while the lane has a task state, and
 * records the row's task state for its file. The lane's hover text is read from the row when
 * asked.
 * @param {LaneRow} row
 */
function renderRowLane(row) {
    rememberRowLane(row);
    const record = laneRecordOf(row);
    const text = chipTextOf(record);
    row.grid.store.set(row.id, {
        laneIcon: chipIconOf(record) || undefined,
        ...(text === "" ? {laneLabel: undefined, laneLabelAt: undefined} : {laneLabel: text}),
    });
}

/** How long the task label stays open after it pops. */
const LANE_LABEL_OPEN_MS = 1500;

/**
 * Opens the row's task label for 1.5 s.
 *
 * It opens once the caller's work is done, because a status change names its task only after
 * it is applied. The label opens in the store, and the grid draws it growing, holding and
 * closing. A label still open stays open for the full time from now rather than growing again.
 * @param {LaneRow} row
 */
function popLaneLabel(row) {
    queueMicrotask(() => {
        const state = row.grid.store.get(row.id);
        if (!state.laneLabel) {
            return;
        }
        const now = performance.now();
        const openedAt = state.laneLabelAt;
        if (openedAt !== undefined && now - openedAt < (state.laneLabelMs ?? 0)) {
            row.grid.store.set(row.id, {laneLabelMs: now - openedAt + LANE_LABEL_OPEN_MS});
        } else {
            row.grid.store.set(row.id, {laneLabelAt: now, laneLabelMs: LANE_LABEL_OPEN_MS});
        }
    });
}

/**
 * Gives a run's task's name and icon to the rows that came to it before they were known.
 * @param {string} taskJobId
 * @param {string} label
 * @param {string} [icon]
 */
function nameRunOnRows(taskJobId, label, icon = "") {
    laneRowsForJob(taskJobId).forEach((row) => {
        const missing = [["data-task-label", label], ["data-task-icon", icon]]
            .filter(([name, value]) => value !== "" && row.getAttribute(name) === null);
        if (missing.length > 0) {
            missing.forEach(([name, value]) => row.setAttribute(name, value));
            renderRowLane(row);
        }
    });
}

/**
 * Opens the task log of the job a row names, in the page's one modal anchor, so a second
 * open replaces the log rather than adding a second #task-log-modal.
 * @param {LaneRow} row
 * @returns {boolean} Whether the row names a job.
 */
function openRowTaskLog(row) {
    const jobId = row.getAttribute("data-task-job-id") || "";
    if (jobId === "") {
        return false;
    }
    window.htmx?.ajax("GET", taskLogUrl(jobId, row.getAttribute("data-row-id") || ""), {
        target: "#task-log-modal-anchor", swap: "innerHTML",
    });
    return true;
}

/** The gap between a chip and the card it opens, and the card's least distance from the window's edge. */
const CARD_GAP = 4;
const CARD_MARGIN = 8;

/**
 * The card a chip opened, while it is open.
 * @type {{element: HTMLElement, handle: import("app/menu-controller").MenuHandle} | null}
 */
let openCard = null;

/** Closes the card a chip opened, if one is open. */
function closeRowTaskCard() {
    const card = openCard;
    openCard = null;
    card?.handle.release();
    card?.element.remove();
}

/**
 * Places a card under the place it opened from, or over it when the window has no room below,
 * and inside the window's width.
 *
 * @param {HTMLElement} element
 * @param {DOMRect} at
 */
function placeCard(element, at) {
    const height = element.offsetHeight;
    const width = element.offsetWidth;
    const below = at.bottom + CARD_GAP;
    const top = below + height <= window.innerHeight - CARD_MARGIN ? below : Math.max(CARD_MARGIN, at.top - CARD_GAP - height);
    const left = Math.max(CARD_MARGIN, Math.min(at.left, window.innerWidth - CARD_MARGIN - width));
    element.style.top = top + "px";
    element.style.left = left + "px";
}

/**
 * Opens the card that says what a row's run did to its file, at the chip. The server writes the
 * card from the run's own result, and its Open the Task Log button opens the log for
 * troubleshooting. A click outside the card or Escape closes it.
 *
 * @param {LaneRow} row
 * @param {DOMRect} at where the chip is on the page
 * @returns {boolean} Whether the row names a run.
 */
function openRowTaskCard(row, at) {
    const jobId = row.getAttribute("data-task-job-id") || "";
    if (jobId === "") {
        return false;
    }
    closeRowTaskCard();
    const element = document.createElement("div");
    element.className = "popover popover--fixed";
    element.dataset.taskFileCard = row.id;
    document.body.append(element);
    placeCard(element, at);
    element.addEventListener("click", (event) => {
        if (event.target instanceof Element && event.target.closest("[data-task-file-card-log]")) {
            closeRowTaskCard();
            openRowTaskLog(row);
        }
    });
    const card = {element, handle: openMenu({element, dismiss: closeRowTaskCard})};
    openCard = card;
    const lane = laneStateOfStatus(rowStatusOf(row)) ?? "";
    const query = new URLSearchParams({media_file_id: row.id, lane});
    const loaded = window.htmx?.ajax("GET", `/partials/task-file-card/${encodeURIComponent(jobId)}?${query}`, {target: element, swap: "innerHTML"});
    // A request that fails swaps nothing in, so the card says so rather than staying empty.
    void Promise.resolve(loaded).catch(() => undefined).then(() => {
        if (openCard !== card) {
            return;
        }
        if (element.childElementCount === 0) {
            element.innerHTML = emptyLineHtml("Tabularr could not read what this run did to the file.", {error: true});
        }
        placeCard(element, at);
    });
    return true;
}

/** Binds the lane to every canvas grid the page builds. */
function initRowLaneActions() {
    onMediaGrid(bindGridLanes);
    if (!asksOnOpen) {
        asksOnOpen = true;
        document.addEventListener("live-updates-opened", () => void settleRunsEndedUnheard());
    }
}

/** Whether the runs the lanes wait on are asked about each time live updates open. */
let asksOnOpen = false;

/** The run statuses that end a run, each with the row status a run's end gives its rows. */
const ENDED_RUN_STATUSES = Object.freeze({completed: "completed", completed_with_errors: "failed", failed: "failed", canceled: "failed"});

/**
 * Asks once about each run that rows still show as queued or running, and settles the rows of
 * each run that ended, because the hub replays nothing a tab missed while its connection was
 * down, so a run that ended then would leave its rows queued or running for the life of the page.
 * A run that is gone settles as canceled, which leaves a row as it was before the run.
 */
async function settleRunsEndedUnheard() {
    const grid = getMediaGrid();
    if (!grid) {
        return;
    }
    /** @type {Set<string>} */
    const waiting = new Set();
    for (const [, state] of grid.store.entries()) {
        const jobId = String(state.taskJobId || "");
        const status = String(state.lane || "idle");
        if (jobId !== "" && status !== "idle" && !TERMINAL_ROW_STATUSES.has(status) && !runHasEnded(jobId)) {
            waiting.add(jobId);
        }
    }
    for (const jobId of waiting) {
        const response = await requestJson("/ui/tasks/" + encodeURIComponent(jobId), {cache: "no-store"});
        const status = response.status === 404 ? "canceled" : String((response.ok ? response.data?.data?.job?.status : "") || "").toLowerCase();
        const ended = /** @type {Record<string, string>} */ (ENDED_RUN_STATUSES)[status];
        if (ended) {
            const known = pendingJobStatusMap.get(jobId);
            storeLatestJobState(jobId, ended, String(known?.taskKey || ""), String(known?.label || ""), String(known?.icon || ""));
            settleRowsOfEndedRun(jobId, status);
        }
    }
}

/**
 * Binds the lane to a new canvas grid: its rows take the task state their files had, a click
 * on a task chip opens the card of what the run did to the file, and a pointer that comes to rest
 * on a chip opens its task label. The click handler prevents the grid's default, so neither the
 * checkbox nor the detail panel take it.
 *
 * @param {MediaGrid} grid
 */
function bindGridLanes(grid) {
    restoreGridLanes(grid);
    grid.onHover((hover) => {
        if (hover?.part === "lane" && hover.row.kind === "file") {
            popLaneLabel(new GridLaneRow(grid, String(hover.row.id), hover.row));
        }
    });
    grid.on("click", (event) => {
        if (event.part !== "lane" || event.row.kind !== "file") {
            return;
        }
        const row = new GridLaneRow(grid, String(event.row.id), event.row);
        if (!row.hasAttribute("data-task-job-id") || !LANE_STATE_BY_ROW_STATUS[rowStatusOf(row)]) {
            return;
        }
        event.preventDefault();
        const cell = grid.cellRect(event.index, "__select");
        const pointer = event.event;
        openRowTaskCard(row, cell ?? new DOMRect(pointer?.clientX ?? 0, pointer?.clientY ?? 0, 0, 0));
    });
}

// "skipped" and "no-op" are final outcomes for a file, as completed, updated and failed are,
// and the lane draws them. Left out of the sets below, canApplyRowStatusTransition() falls
// through to the default priority of 0 and refuses them from queued and scanning, which are
// the only two states a row is in when its file finishes. Both producers reach that: the
// task-file-updated-event listener in global-events.js and the Mercure file.status batch in
// mercure.js.
const TERMINAL_ROW_STATUSES = new Set(["completed", "updated", "unchanged", "blocked", "deferred", "failed", "skipped", "no-op"]);
const ROW_STATUS_PRIORITY = /** @type {Record<string, number>} */ (Object.freeze({
    idle: 0, queued: 1, scanning: 2, completed: 3, updated: 3, unchanged: 3, blocked: 3, deferred: 3, failed: 3, skipped: 3, "no-op": 3,
}));

/** @param {string} currentStatus @param {string} nextStatus */
function canApplyRowStatusTransition(currentStatus, nextStatus) {
    const current = String(currentStatus || "idle").toLowerCase();
    const next = String(nextStatus || "").toLowerCase();
    if (!next) {
        return false;
    }
    if (current === next) {
        return true;
    }

    if (TERMINAL_ROW_STATUSES.has(current) && !TERMINAL_ROW_STATUSES.has(next)) {
        return false;
    }

    return (ROW_STATUS_PRIORITY[next] ?? 0) >= (ROW_STATUS_PRIORITY[current] ?? 0);
}

/** Whether the page saw a run end. @param {string} taskJobId */
function runHasEnded(taskJobId) {
    return TERMINAL_ROW_STATUSES.has(pendingJobStatusMap.get(taskJobId)?.mappedStatus ?? "");
}

/**
 * Keeps the result a row shows, for when the run that takes the row over ends with none.
 * @param {LaneRow} row
 */
function keepPriorResult(row) {
    const record = laneRecordOf(row);
    if (TERMINAL_ROW_STATUSES.has(record.status)) {
        priorResultByFileId.set(row.id, record);
    }
}

/**
 * Takes a run off a row it has no result for, which shows the result it showed before.
 * @param {LaneRow} row
 */
function clearRunFromRow(row) {
    const prior = priorResultByFileId.get(row.id);
    priorResultByFileId.delete(row.id);
    setLaneRecord(row, prior ?? {status: "", jobId: "", label: "", icon: "", reason: ""});
}

/**
 * Gives a row the status a run reports for its file, with the run's job and its task's name.
 *
 * "idle" says the run has no result for the file. An event that names no run changes nothing,
 * because a result nobody can open the log of belongs to no run.
 * @param {LaneRow} row
 * @param {string|number|null|undefined} taskJobId
 * @param {string} nextStatus
 * @param {{label?: string, icon?: string, logContext?: string, reason?: string}} [options]
 */
function applyRowStatus(row, taskJobId, nextStatus, options = {}) {
    const jobId = String(taskJobId || "");
    const next = String(nextStatus || "").toLowerCase();
    if (!isLaneRow(row) || jobId === "" || next === "") {
        return false;
    }
    const held = laneRecordOf(row);
    const sameRun = held.jobId === jobId;
    const currentStatus = sameRun ? rowStatusOf(row) : "idle";
    const transition = {from: rowStatusOf(row), to: next, rowId: row.id, fromJobId: held.jobId || null, taskJobId: jobId, context: options.logContext};
    if (next === "idle") {
        if (!sameRun || TERMINAL_ROW_STATUSES.has(currentStatus)) {
            return false;
        }
        clearRunFromRow(row);
        liveUpdateLog("row.status.transition-applied", transition);
        return true;
    }
    const finished = TERMINAL_ROW_STATUSES.has(next);
    const refused = sameRun ? !canApplyRowStatusTransition(currentStatus, next) : !finished && runHasEnded(jobId);
    if (refused) {
        liveUpdateLog("row.status.transition-skipped", transition, "warn");
        return false;
    }
    if (finished) {
        priorResultByFileId.delete(row.id);
    } else if (!sameRun) {
        keepPriorResult(row);
    }
    setLaneRecord(row, {
        status: next,
        jobId,
        label: options.label || String(pendingJobStatusMap.get(jobId)?.label || "") || (sameRun ? held.label : ""),
        icon: options.icon || String(pendingJobStatusMap.get(jobId)?.icon || "") || (sameRun ? held.icon : ""),
        reason: String(options.reason || "").replace(/[.]+$/, ""),
    });
    // The label names the task when a run reaches the file, and says what it did there. A file
    // it left alone says so on hover, because a run can leave thousands.
    const reachesFile = !LANE_STATE_BY_ROW_STATUS[currentStatus] && Boolean(LANE_STATE_BY_ROW_STATUS[next]);
    const saysWhat = ["blocked", "updated", "completed"].includes(next) && Boolean(options.reason);
    if (reachesFile || ((saysWhat || ["failed", "deferred"].includes(next)) && currentStatus !== next)) {
        popLaneLabel(row);
    }
    liveUpdateLog("row.status.transition-applied", transition);
    return true;
}

/**
 * Settles the rows of a run that ended. A file's own event has given its row a result by then.
 *
 * A row still waiting was never reached, so it shows what it showed before the run. The file in
 * flight takes the run's own end, except where a canceled run or one with failures says
 * nothing about that one file.
 * @param {string} taskJobId
 * @param {string} runStatus the run's own status, such as "completed_with_errors"
 */
function settleRowsOfEndedRun(taskJobId, runStatus) {
    laneRowsForJob(taskJobId).forEach((row) => {
        const status = rowStatusOf(row);
        if (TERMINAL_ROW_STATUSES.has(status)) {
            return;
        }
        const result = status === "scanning" && (runStatus === "completed" || runStatus === "failed") ? runStatus : "idle";
        applyRowStatus(row, taskJobId, result, {logContext: "task.progress.run-ended"});
    });
}

/** @param {string} taskJobId @param {string} mappedStatus @param {string} taskKey @param {string} label @param {string} [icon] */
function storeLatestJobState(taskJobId, mappedStatus, taskKey, label, icon = "") {
    if (!taskJobId) {
        return false;
    }

    const existing = pendingJobStatusMap.get(taskJobId);
    const currentStatus = existing?.mappedStatus ? existing.mappedStatus : "idle";
    const nextStatus = mappedStatus || currentStatus;

    if (!canApplyRowStatusTransition(currentStatus, nextStatus)) {
        return false;
    }

    pendingJobStatusMap.set(taskJobId, {
        mappedStatus: nextStatus, taskKey, label, icon,
    });
    if (TERMINAL_ROW_STATUSES.has(nextStatus)) {
        scheduleJobStateCleanup(taskJobId);
    }
    return true;
}

// A finished job never broadcasts again, so its entry in pendingJobStatusMap and in
// rowScopedLiveJobIds, which settle a launch race, is dead weight once the job is terminal. Without this cleanup both grow for the life of the page.
const JOB_STATE_CLEANUP_DELAY_MS = 60000;

/** @param {string} taskJobId */
function scheduleJobStateCleanup(taskJobId) {
    setTimeout(() => {
        pendingJobStatusMap.delete(taskJobId);
        rowScopedLiveJobIds.delete(taskJobId);
    }, JOB_STATE_CLEANUP_DELAY_MS);
}

/**
 * A path as a launch's folders and the rows are compared. Only a Windows path is read in any
 * letter case, because two folders on Linux can differ in case alone.
 * @param {string} path
 */
function normalizeTaskPath(path) {
    const normalized = String(path || "").replace(/\\+/g, "/").replace(/\/+$/, "");
    return /^(?:[a-z]:|\/\/)/i.test(normalized) ? normalized.toLowerCase() : normalized;
}

/** @param {string} filePath @param {string} folderPath */
function rowPathFallsUnderFolder(filePath, folderPath) {
    const fileNorm = normalizeTaskPath(filePath);
    const folderNorm = normalizeTaskPath(folderPath);
    if (fileNorm === "" || folderNorm === "") {
        return false;
    }
    return fileNorm === folderNorm || fileNorm.startsWith(folderNorm + "/");
}

/**
 * Queues a row for a task that was just launched, naming the task for the hover text. A row the
 * run's own events reached first keeps what they gave it.
 * @param {LaneRow} row @param {string} taskKey @param {string} taskJobId
 */
function queueRowStatus(row, taskKey, taskJobId) {
    if (!isLaneRow(row) || taskJobId === "") {
        return;
    }
    const held = laneRecordOf(row);
    if (held.jobId === taskJobId && held.status !== "") {
        return;
    }
    keepPriorResult(row);
    trackRowScopedJobId(taskJobId, "queueRowStatus");
    const def = getTaskDefByKey(String(taskKey || ""));
    setLaneRecord(row, {
        status: "queued",
        jobId: taskJobId,
        label: String(pendingJobStatusMap.get(taskJobId)?.label || "") || ((def?.label) ? String(def.label) : String(taskKey || "")),
        icon: String(pendingJobStatusMap.get(taskJobId)?.icon || def?.icon || ""),
        reason: "",
    });
    popLaneLabel(row);
}

// The latest known task-progress state, keyed by task_job_id as a string. It names a run's task
// on its rows, and says that a run has ended to a launch whose response comes after.
const pendingJobStatusMap = new Map(); // jobIdStr -> { mappedStatus, taskKey, label, icon }

const rowScopedLiveJobIds = new Set();

/** @param {string} taskJobId @param {string} [source] @param {number|null} [mediaFileId] */
function trackRowScopedJobId(taskJobId, source = "unknown", mediaFileId = null) {
    const normalized = String(taskJobId || "").trim();
    if (normalized !== "") {
        const wasTracked = rowScopedLiveJobIds.has(normalized);
        rowScopedLiveJobIds.add(normalized);
        liveUpdateLog("live.job-scope.track", {
            taskJobId: normalized, source, mediaFileId, added: !wasTracked, trackedJobCount: rowScopedLiveJobIds.size,
        });
    }
}

/** @param {string} taskKey @param {number[]} [mediaFileIds] @param {string[]} [folderPaths] @param {string} [taskJobId] */
function queueAffectedRowsForTask(taskKey, mediaFileIds = [], folderPaths = [], taskJobId = "") {
    if (taskJobId) {
        trackFolderTaskJob(taskJobId, {launched: true});
    }
    // A short run can end before its launch is answered, and then nothing waits for it. The rows
    // it worked on have their results from their own events.
    if (runHasEnded(taskJobId)) {
        return;
    }

    const normalizedFolders = folderPaths
        .map((path) => normalizeTaskPath(path))
        .filter((path) => path !== "");
    const grid = getMediaGrid();

    // The canvas grid queues the rows it holds. A launch over a whole library names far more
    // files than the grid holds, and those take their state from their own events as the run
    // reaches them.
    if (grid) {
        const named = new Set(mediaFileIds.map((id) => String(Number(id))));
        for (const row of grid.heldRows()) {
            if (row.kind !== "file") {
                continue;
            }
            const filePath = String(row.attrs.file_path ?? "");
            if (named.has(String(row.id)) || normalizedFolders.some((folderPath) => rowPathFallsUnderFolder(filePath, folderPath))) {
                queueRowStatus(new GridLaneRow(grid, String(row.id), row), taskKey, taskJobId);
            }
        }
    }
}

function initSidebarScanDiagnostics() {
    if (!window.htmx) {
        return;
    }

    // Keep each job's last visible log line across a swap, so a stripped verbose or debug
    // line does not flicker the card.
    /** @type {Record<string, string>} */
    const _sidebarLastLog = {};

    window.htmx.on("htmx:beforeSwap", (/** @type {*} */ event) => {
        if (event.target?.id === "sidebar-scan-activity") {
            event.target.querySelectorAll(".sidebar-task[data-job-id]").forEach((/** @type {HTMLElement} */ card) => {
                const jobId = card.dataset.jobId;
                const logLines = card.querySelectorAll(".sidebar-scan-line");
                logLines.forEach((/** @type {Element} */ line) => {
                    const strong = line.querySelector("strong");
                    if (strong?.textContent.trim().replace(/:$/, "") === "Log") {
                        if (jobId) {
                            _sidebarLastLog[jobId] = /** @type {HTMLElement} */ (line).innerHTML;
                        }
                    }
                });
            });
        }
    });

    window.htmx.on("htmx:afterSwap", (/** @type {*} */ event) => {
        const el = event.target?.id === "sidebar-scan-activity"
            ? event.target
            : (event.detail?.target?.id === "sidebar-scan-activity"
                ? event.detail.target
                : null);
        if (!el) {
            return;
        }
        el.querySelectorAll(".sidebar-task[data-job-id]").forEach((/** @type {HTMLElement} */ card) => {
            const jobId = card.dataset.jobId;
            if (!jobId || !_sidebarLastLog[jobId]) {
                return;
            }
            const hasLog = Array.from(card.querySelectorAll(".sidebar-scan-line")).some((line) => {
                const strong = line.querySelector("strong");
                return strong?.textContent.trim().replace(/:$/, "") === "Log";
            });
            if (!hasLog) {
                const linesContainer = card.querySelector(".sidebar-scan-activity-lines");
                if (linesContainer) {
                    const div = document.createElement("div");
                    div.className = "sidebar-scan-line";
                    div.innerHTML = _sidebarLastLog[jobId];
                    linesContainer.appendChild(div);
                }
            } else {
                // Store the latest visible log line.
                card.querySelectorAll(".sidebar-scan-line").forEach((/** @type {Element} */ line) => {
                    const strong = line.querySelector("strong");
                    if (strong?.textContent.trim().replace(/:$/, "") === "Log") {
                        _sidebarLastLog[jobId] = line.innerHTML;
                    }
                });
            }
        });
        // Drop the stale job ids.
        Object.keys(_sidebarLastLog).forEach((jobId) => {
            if (!el.querySelector(`.sidebar-task[data-job-id="${jobId}"]`)) {
                delete _sidebarLastLog[jobId];
            }
        });
    });

    window.htmx.on("htmx:responseError", (/** @type {*} */ event) => {
        if (event.target?.id === "sidebar-scan-activity") {
            log.debug("Sidebar scan HTMX response error.", {
                statusCode: event?.detail?.xhr?.status || null,
            });
        }
    });
}

export {
    applyRowStatus,
    canApplyRowStatusTransition,
    initRowLaneActions,
    initSidebarScanDiagnostics,
    isLaneRow,
    LANE_STATES,
    laneRowForFile,
    laneRowsForJob,
    laneStateByFileId,
    laneStateOfStatus,
    laneTooltipText,
    normalizeTaskPath,
    openRowTaskCard,
    openRowTaskLog,
    pendingJobStatusMap,
    popLaneLabel,
    transferRowLane,
    queueAffectedRowsForTask,
    nameRunOnRows,
    queueRowStatus,
    renderRowLane,
    restoreGridLanes,
    rowPathFallsUnderFolder,
    rowScopedLiveJobIds,
    settleRowsOfEndedRun,
    storeLatestJobState,
    trackRowScopedJobId,
};
