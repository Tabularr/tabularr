/**
 * The task monitor modal. It owns the sorted file list, the progress band, the outcome
 * tabs, the search, the pagination, following the run live, the side panel toggle, and
 * the HTMX hooks.
 *
 * Its live updates come from app/mercure-stream, which holds the browser's one EventSource.
 * The modal names the per-job topics it needs while it is open and withdraws them when it
 * closes, because the server suppresses a publish to a topic nobody subscribes to.
 *
 * The PHP partial's inline bootstrap starts it through the public
 * `mediaUi.initTaskMonitor(jobId, mercureUrl)` bridge.
 */

import {queueAffectedRowsForTask} from "app/row-status";
import {parsePayload} from "app/json-payload";
import {extractErrorMessage} from "app/core";
import {countText, formatCount, remaining} from "app/count-formatter";
import {registerActions} from "app/actions";
import {dom} from "app/dom";
import {createLogger, debugChannelOverride, disableDebugChannel, enableDebugChannel} from "app/debug";
import {pushLayer} from "app/escape-layers";
import {toast} from "app/toast";
import {iconClasses, iconGlyph} from "app/icons";
import {addMercureTopicsFromUrl, isMercureLive, onMercureEvent, onMercureOpen, removeMercureTopics} from "app/mercure-stream";
import {openMenu} from "app/menu-controller";
import {morphChildren, morphElement} from "app/dom-morph";
import {setValueTitle} from "app/value-title";
import {openDryRunOptions} from "app/task-picker";

const log = createLogger("task-monitor", "Task monitor lifecycle, refreshes and live events");

// The state, held at module scope.
const bootstrap = () => window.mediaUiBootstrap;
const mercureCfg = () => bootstrap().mercure;
const events = () => mercureCfg().events;

/** @type {Record<string, number>} */
const scrollState = {};
/**
 * The row at the top of a paused reader's view and its offset from the list's top, per job,
 * so a pull puts that row back where it was even when rows above it change height.
 *
 * @type {Record<string, {mediaFileId: string, offset: number}>}
 */
const scrollAnchors = {};
let pendingModalLoads = 0;
let activeJobId = "";
let lastRefreshAt = 0;
/** @type {XMLHttpRequest | null} */
let refreshXhr = null;
let refreshPending = false;
/** @type {WeakMap<XMLHttpRequest, Element | null>} */
const refreshModals = new WeakMap();
/** @type {Record<string, {page: number, pageSize: number, tab: string, following: boolean, tooFast?: boolean, followChosen?: boolean, openUnits: Set<number>}>} */
const queryState = {};
/** @type {number | null} */
let searchTimer = null;
/** @type {((e: Event) => void) | null} */
let listScrollHandler = null;

/** Where the side panel's shown or hidden state is remembered, per browser. */
const SIDE_PANEL_KEY = "taskMonitor.sidePanel";
/**
 * The row view toggles: the storage key each is remembered under, and the class it puts on
 * the modal's content, which the row CSS reads.
 */
const VIEW_TOGGLES = {
    "details": {key: "taskMonitor.details", className: "tm-show-details", defaultOn: true},
    "full-paths": {key: "taskMonitor.fullPaths", className: "tm-show-full-paths", defaultOn: false},
    "times": {key: "taskMonitor.times", className: "tm-show-times", defaultOn: false},
};
/** @type {import("app/menu-controller").MenuHandle|null} */
let filesMenuEscapeLayer = null;
/** The side panel's layer while it covers the list. @type {import("app/escape-layers").EscapeLayer|null} */
let sidePanelLayer = null;
/** @type {import("app/escape-layers").EscapeLayer|null} */
let monitorEscapeLayer = null;
/** Scrolling this far from the followed position pauses following. */
const FOLLOW_SCROLL_SLACK_PX = 40;
/**
 * A run that finishes more files a second than this moves the followed file faster than a
 * person can read the list. A pull lands every 1.5 seconds at the most, so at this pace each
 * pull moves the list six rows or more, which is about half of what the list shows, and no row
 * stays in view long enough to read. The list then stops following by itself and says so.
 */
const FOLLOW_MAX_FILES_PER_SECOND = 4;
/** The pace is measured over at least this long, so one burst of quick files does not stop following. */
const FOLLOW_PACE_MIN_SPAN_MS = 3000;
/** Only the pulls of this last stretch count toward the pace, so a slow start does not hide a fast run. */
const FOLLOW_PACE_WINDOW_MS = 10000;
/** The finished-file counts of the recent pulls, with when each landed. @type {Array<{at: number, done: number}>} */
let paceSamples = [];
/**
 * The restores started from a monitor that have not ended yet, keyed by the monitor's job id
 * and the row's file id, each with the id of the task that restores it. It outlives the modal,
 * so a monitor closed and opened again still marks the row until the restore ends.
 * @type {Map<string, {monitorJobId: string, fileId: string, restoreJobId: string}>}
 */
const pendingRestores = new Map();
let followedScrollTop = 0;
const SEARCH_DEBOUNCE_MS = 220;
let destroying = false;
/** Removes the listeners this modal registered on the shared stream. */
/** @type {Array<() => void>} */
let streamListenerOffs = [];
let hooksInstalled = false;
let taskProgressHandlerInstalled = false;
/** @type {((event: CustomEvent) => void) | null} */
let taskProgressHandler = null;
let terminalRefreshFired = false;
/** The file in flight the last progress event named, so a new one pulls the list once. */
let lastInFlightMediaFileId = "";
/** @type {((e: any) => void) | null} */
let beforeRequestHandler = null;
/** @type {((e: any) => void) | null} */
let beforeSwapHandler = null;
/** @type {((e: any) => void) | null} */
let afterSwapHandler = null;
/** @type {((e: any) => void) | null} */
let afterRequestHandler = null;
/** @type {((e: any) => void) | null} */
let sendAbortHandler = null;
/** @type {((e: any) => void) | null} */
let responseErrorHandler = null;

// Helpers.

/** @param {string | number} jobId */
function getQueryState(jobId) {
    const key = String(jobId || "");
    if (key === "") {
        return null;
    }
    if (!queryState[key]) {
        // A page size of 0 leaves the size to the server until its page meta names one.
        // tooFast says the list stopped following by itself, and followChosen that the person
        // chose to follow again after that, which the pace then leaves alone.
        queryState[key] = {page: 1, pageSize: 0, tab: "all", following: true, tooFast: false, followChosen: false, openUnits: new Set()};
    }
    return queryState[key];
}

function hasRows() {
    return document.querySelectorAll("#task-monitor-files-body .task-monitor-row").length > 0;
}

/**
 * Derives a readable estimate of the time remaining, from the percent and the ISO timestamp
 * the job started at. It returns "" where no estimate can be computed.
 * @param {number} percent
 * @param {string} status
 * @param {string} startedAtIso
 * @return {string}
 */
function computeEta(percent, status, startedAtIso) {
    const isActive = status === "running" || status === "starting";
    if (!isActive || !startedAtIso || percent <= 0 || percent >= 100) {
        return "";
    }
    const startMs = Date.parse(startedAtIso);
    if (!Number.isFinite(startMs)) {
        return "";
    }
    const elapsedSec = Math.max(1, Math.round((Date.now() - startMs) / 1000));
    return remaining(Math.round((elapsedSec / percent) * (100 - percent)));
}

/**
 * Maps the `diag_debug` URL or storage switch onto the task-monitor debug channel.
 *
 * One turns the channel to debug, and `diag_debug=0` in the URL returns it to its default
 * level, so warnings still print. The channel is written only when it changes, because
 * every write prints a console note.
 */
function configureDebugChannel() {
    const setting = new URLSearchParams(window.location.search).get("diag_debug");
    let wanted = setting === "1";
    if (setting !== "0" && setting !== "1") {
        try {
            wanted = localStorage.getItem("media_ui_diag_debug") === "1";
        } catch {
            wanted = false;
        }
    }
    const override = debugChannelOverride("task-monitor");
    if (wanted && override !== "debug") {
        enableDebugChannel("task-monitor");
    } else if (setting === "0" && override !== "") {
        disableDebugChannel("task-monitor");
    }
}

// The refresh, which the EventSource open and reconnect paths call directly.

/**
 * Pulls the file list, with the progress band and the tabs out of band.
 *
 * Every pull patches the rows in place, so each file's status stays current on the page the
 * reader is on and a row that did not change stays the same node. A reader who stopped
 * following keeps their page and their place, which the afterSwap hook restores from the row
 * that was at the top of the view. A live pull waits while a row's Files menu is open or
 * the reader is selecting text in the list, and runs once they are done.
 *
 * @param {{live?: boolean}} [options]
 */
function requestRefresh(options = {}) {
    if (destroying) {
        log.debug("refresh skipped (modal destroying)", {});
        return;
    }
    const jobId = String(activeJobId || "");
    if (!jobId || !window.htmx) {
        log.debug("refresh skipped (missing jobId or htmx)", {jobId, hasHtmx: Boolean(window.htmx)});
        return;
    }
    const inner = dom.taskMonitorInner();
    if (!inner) {
        return;
    }
    if (options.live === true && (refreshXhr !== null || filesMenuOpen() || selectingInList())) {
        refreshPending = true;
        return;
    }
    refreshPending = false;
    if (refreshTimer !== null) {
        window.clearTimeout(refreshTimer);
        refreshTimer = null;
    }
    lastRefreshAt = Date.now();

    const params = [];
    // The page and the page size come from the module's state rather than from the rendered
    // #tmr-page-meta. That meta is the server's echo of the page already in hand, so deriving
    // the request from it asks for the current page again and discards the Next, Prev or
    // per-page choice. The afterSwap handler brings the state back from the meta afterwards,
    // which is how a clamp on the server reconciles.
    const state = getQueryState(jobId);
    if (state?.following) {
        params.push("follow_live=1");
    }
    const page = Math.max(1, Number(state?.page ?? 1));
    const pageSize = Math.max(0, Math.min(500, Number(state?.pageSize ?? 0)));
    if (page > 1) {
        params.push("page=" + encodeURIComponent(String(page)));
    }
    if (pageSize > 0) {
        params.push("page_size=" + encodeURIComponent(String(pageSize)));
    }
    const tab = String(state?.tab || "all");
    if (tab !== "all") {
        params.push("tab=" + encodeURIComponent(tab));
    }
    const searchVal = String(/** @type {HTMLInputElement | null} */ (dom.taskMonitorFilterSearch())?.value || "").trim();
    if (searchVal !== "") {
        params.push("q=" + encodeURIComponent(searchVal));
    }
    // The season or title rows the reader opened, which the pull lists the files of.
    const openUnits = Array.from(state?.openUnits ?? []);
    if (openUnits.length > 0) {
        params.push("open=" + encodeURIComponent(openUnits.join(",")));
    }
    // While push is down no progress event reaches the Stages card, so the pull brings the card
    // with it. With push up the card follows the live updates, which a pull would only repeat.
    if (!isMercureLive()) {
        params.push("stages=1");
    }

    const qs = params.length > 0 ? "?" + params.join("&") : "";
    const url = "/partials/task-monitor/" + jobId + "/files" + qs;

    log.debug("refresh requested", {jobId, url, timestamp: lastRefreshAt});
    const request = window.htmx.ajax("GET", url, {source: inner, target: "#task-monitor-inner", swap: "innerHTML"});
    request?.catch(() => log.debug("refresh interrupted", {jobId, url}));
}

const REFRESH_MIN_INTERVAL_MS = 1500;
/** @type {number | null} */
let refreshTimer = null;

/**
 * Coalesces a burst of refresh triggers, which are the row events, the discovery batches, the
 * EventSource reconnects and the fallback polls, into at most one full pull per
 * REFRESH_MIN_INTERVAL_MS.
 *
 * The full pull is the authority. It applies the filters, the pagination, the counts and the
 * status bar, and an individual event is a hint that a pull is worth doing.
 *
 * @param {string} reason for the console diagnostics alone
 */
function scheduleCoalescedRefresh(reason) {
    if (destroying || String(activeJobId || "") === "") {
        return;
    }
    if (refreshTimer !== null) {
        return; // one pending refresh at a time, and a later trigger rides along
    }
    const elapsed = Date.now() - lastRefreshAt;
    const delay = Math.max(0, REFRESH_MIN_INTERVAL_MS - elapsed);
    refreshTimer = window.setTimeout(function () {
        refreshTimer = null;
        requestRefresh({live: true});
    }, delay);
    log.debug("refresh coalesced", {reason, delay});
}

const FALLBACK_POLL_MS = 5000;
/** @type {number | null} */
let fallbackPollTimer = null;

/**
 * The fallback for a hub that is down. While the modal is open, the job has not reached a
 * terminal status and the shared stream is not live, it converges through slow pulls.
 * With a healthy hub the interval does nothing on every tick.
 *
 * It is the sanctioned Mercure fallback, mirroring installScanFallbackPoll in
 * media-table-scan.js. The gate stays this narrow, because it never polls while push is
 * delivering.
 */
function installFallbackPoll() {
    if (fallbackPollTimer !== null) {
        return;
    }
    fallbackPollTimer = window.setInterval(function () {
        if (destroying || !dom.taskMonitorModal()) {
            return;
        }
        const status = String(dom.taskMonitorProgress()?.getAttribute("data-job-status") || "").toLowerCase();
        if (["completed", "completed_with_errors", "failed", "canceled"].includes(status)) {
            return;
        }
        if (isMercureLive()) {
            return;
        }
        scheduleCoalescedRefresh("fallback-poll");
    }, FALLBACK_POLL_MS);
}

// Updating the progress bar from the Mercure task.progress events.

/**
 * @param {{percent?: number, status?: string, message?: string}} payload
 */
function applyProgressFromMercure(payload) {
    const progressRoot = dom.taskMonitorProgress();
    const pctEl = dom.taskMonitorProgressPct();
    if (!progressRoot || !pctEl) {
        return;
    }

    let percent = Number(payload.percent);
    if (!Number.isFinite(percent)) {
        percent = Number(progressRoot.getAttribute("data-server-percent") || "0");
    }
    percent = Math.max(0, Math.min(100, percent));

    const previousStatus = progressRoot.getAttribute("data-job-status") || "";
    const status = String(payload.status || previousStatus || "running").toLowerCase();
    if (status !== previousStatus) {
        scheduleCoalescedRefresh("status-changed");
    }
    const isTerminal = status === "completed" || status === "completed_with_errors" || status === "failed" || status === "canceled";
    const isActive = status === "running" || status === "starting" || status === "queued" || status === "cancel_requested";

    // Only a completed job is 100 percent by definition, and a failed or canceled one shows
    // how far it got. It matches the server's rule in task-monitor-files.php, and the two
    // agree.
    if (status === "completed" || status === "completed_with_errors") {
        percent = 100;
    }

    // The bar's segments are the outcome counts by tab, which only a pull knows, so the event
    // moves the percent and the count beside it, and the next pull redraws the segments.
    pctEl.textContent = String(percent) + "%";
    showLiveCounts(progressRoot, /** @type {*} */ (payload).result_counts);
    progressRoot.setAttribute("data-server-percent", String(percent));
    progressRoot.setAttribute("data-job-status", status);

    // Compute the estimate again from the authoritative percent and start time.
    const etaEl = document.getElementById("task-monitor-progress-eta");
    if (etaEl) {
        etaEl.textContent = computeEta(percent, status, progressRoot.getAttribute("data-started-at") || "");
    }

    // completed_with_errors is a terminal state for a job that finished with item failures,
    // so it carries its own label and the amber tone.
    const nothingDone = status === "completed" && document.getElementById("task-monitor-footer")?.dataset.nothingDone === "1";
    const displayStatus = nothingDone ? "Nothing done" : status === "completed_with_errors"
        ? "Completed with errors"
        : status.replace(/_/g, " ").replace(/\b\w/g, c => c.toUpperCase());
    const statusEl = dom.taskMonitorProgressStatus();
    if (statusEl) {
        // A class rather than an inline hex value, because the server renders the same classes
        // from task-monitor-files.php and a color written here ignores the theme and drifts
        // from it on every Mercure update.
        statusEl.classList.remove("tm-status--failed", "tm-status--completed", "tm-status--completed-with-errors");
        if (status === "failed") {
            statusEl.classList.add("tm-status--failed");
        } else if (nothingDone) {
            statusEl.classList.add("tm-status--completed-with-errors");
        } else if (status === "completed") {
            statusEl.classList.add("tm-status--completed");
        } else if (status === "completed_with_errors") {
            statusEl.classList.add("tm-status--completed-with-errors");
        }
        statusEl.textContent = displayStatus;
    }

    const message = String(payload.message || "");
    const logEl = dom.taskMonitorProgressLog();
    if (logEl) {
        if (isTerminal) {
            if (message !== "") {
                logEl.style.display = "";
                setValueTitle(logEl, message);
                let terminalIcon = iconGlyph("status-success");
                let terminalIconClass = "tm-log-icon--success";
                if (status === "failed") {
                    terminalIcon = iconGlyph("status-error");
                    terminalIconClass = "tm-log-icon--failed";
                } else if (status === "completed_with_errors") {
                    terminalIcon = iconGlyph("status-failed");
                    terminalIconClass = "tm-log-icon--warn";
                }
                logEl.innerHTML = '<i class="fa-solid ' + terminalIcon + " task-monitor-progress-log-icon " + terminalIconClass + '"></i> ' + message.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
            } else {
                logEl.style.display = "none";
            }
        } else if (message !== "") {
            logEl.style.display = "";
            setValueTitle(logEl, message);
    const icon = logEl.querySelector(`i.${iconGlyph("busy-spinner")}`);
            if (icon) {
                logEl.textContent = "";
                logEl.appendChild(icon);
                logEl.appendChild(document.createTextNode(" " + message));
            } else {
    logEl.innerHTML = `<i class="${iconClasses("busy-spinner")} fa-spin task-monitor-progress-log-icon"></i> ` + message.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
            }
        } else if (!isActive) {
            logEl.style.display = "none";
        }
    }

    const cancelBtn = dom.taskMonitorCancelBtn();
    if (cancelBtn) {
        cancelBtn.style.display = isActive ? "" : "none";
    }
    updateResultsLink(status);
    if (isTerminal) {
        const live = liveIndicator();
        if (live) {
            live.hidden = true;
        }
    }

    // The tab counts and the segments of the bar are the server's, and they update on a full
    // pull alone, which is an open, a reconnect, a row event or a terminal status. The event moves
    // the percent, the count beside it, and the status text between pulls.

    if (isTerminal && !terminalRefreshFired) {
        terminalRefreshFired = true;
        log.debug("terminal state reached; triggering full refresh", {status});
        scheduleCoalescedRefresh("terminal");
    }

    log.debug("progress bar updated from Mercure event", {percent, status, message});
}

/**
 * Writes the count beside the percent from the counts a push carries, as "6 of 1,200 files", where
 * the done files are the checked, the failed, and the skipped ones, as the server counts them. A
 * count the server drew without `data-live-counts`, such as one in seasons, keeps what it was drawn
 * with, and neither number goes back, because a pull may already show a later count than a push
 * it overtook.
 *
 * @param {HTMLElement} progressRoot
 * @param {*} counts the push's `result_counts`
 */
function showLiveCounts(progressRoot, counts) {
    const shown = /** @type {HTMLElement | null} */ (progressRoot.querySelector(".tm-progress-counts[data-live-counts]"));
    const doneEl = shown?.querySelector("[data-live-done]");
    const wholeEl = shown?.querySelector("[data-live-whole]");
    if (!shown || !doneEl || !wholeEl || !counts || typeof counts !== "object") {
        return;
    }
    const count = (/** @type {*} */ value) => {
        const n = Number(value);
        return Number.isInteger(n) && n > 0 ? n : 0;
    };
    const shownCount = (/** @type {Element} */ element) => count(String(element.textContent || "").replace(/\D/g, ""));
    const whole = Math.max(count(counts.whole), shownCount(wholeEl));
    if (whole < 1) {
        return;
    }
    const done = Math.min(whole, Math.max(count(counts.evaluated) + count(counts.failed) + count(counts.skipped), shownCount(doneEl)));
    doneEl.textContent = formatCount(done);
    wholeEl.textContent = formatCount(whole);
    const noun = shown.querySelector("[data-live-noun]");
    if (noun) {
        noun.textContent = (whole === 1 ? shown.dataset.nounOne : shown.dataset.nounMany) || noun.textContent;
    }
    shown.hidden = false;
}

/**
 * Pulls the list once when the run names a new file in flight, so that row reads Processing.
 *
 * @param {unknown} mediaFileId the event's current_media_file_id
 */
function noteInFlightFile(mediaFileId) {
    if (mediaFileId === undefined || mediaFileId === null) {
        return;
    }
    const id = String(mediaFileId);
    if (id === "" || id === lastInFlightMediaFileId) {
        return;
    }
    lastInFlightMediaFileId = id;
    scheduleCoalescedRefresh("file-started");
}

/** Reveals the result-set link when a browsable task reaches completion. */
function updateResultsLink(status) {
    const link = dom.taskMonitorResultsLink();
    if (link) {
        link.hidden = status !== "completed" && status !== "completed_with_errors";
    }
}

// The bridge to the global task.progress event.

function bindGlobalTaskProgressBridge() {
    if (taskProgressHandlerInstalled) {
        return;
    }
    taskProgressHandlerInstalled = true;
    taskProgressHandler = /** @type {(event: CustomEvent) => void} */ (function (event) {
        if (destroying) {
            return;
        }
        const jobId = String(activeJobId || "");
        if (jobId === "") {
            return;
        }
        let payload = event?.detail ?? null;
        if (typeof payload === "string") {
            try {
                payload = JSON.parse(payload);
            } catch {
                return;
            }
        }
        if (!payload || typeof payload !== "object") {
            return;
        }
        const eventJobId = String(payload.task_job_id || payload.job_id || "");
        if (noteRestoreProgress(eventJobId, String(payload.status || ""))) {
            return;
        }
        if (eventJobId === "" || eventJobId !== jobId) {
            return;
        }
        log.debug("task.progress received", {activeJobId: jobId, eventJobId, status: String(payload.status || "")});
        applyProgressFromMercure(payload);
        noteInFlightFile(payload.current_media_file_id);
    });
    window.addEventListener("task-progress-event", /** @type {(e: Event) => void} */ (taskProgressHandler));
}

// The HTMX lifecycle hooks.

function installHtmxHooks() {
    if (hooksInstalled) {
        return;
    }
    hooksInstalled = true;

    beforeRequestHandler = /** @type {(e: any) => void} */ (function (e) {
        const path = (e.detail?.pathInfo?.requestPath) || (e.detail?.requestConfig?.path) || "";
        const targetId = e.detail?.target?.id ?? "";
        if (targetId === "task-log-modal-anchor" && path !== "") {
            pendingModalLoads += 1;
            log.debug("Modal-anchor request started.", {path, pendingModalLoads, triggerId: e.detail?.elt?.id ?? ""});
        }
        if (!(e.detail?.target?.id === "task-monitor-inner")) {
            return;
        }
        if (e.detail?.xhr) {
            refreshXhr = e.detail.xhr;
            refreshModals.set(e.detail.xhr, dom.taskMonitorModal());
        }
        const rows = listRows();
        if (!rows) {
            return;
        }
        const modal = dom.taskMonitorModal();
        const jobId = modal?.dataset ? String(modal.dataset.jobId || "") : "";
        if (jobId) {
            scrollState[jobId] = rows.scrollTop;
            const anchor = topVisibleRow(rows);
            if (anchor) {
                scrollAnchors[jobId] = anchor;
            } else {
                delete scrollAnchors[jobId];
            }
        }
        log.debug("Monitor inner refresh request started.", {jobId, path, scrollTop: rows.scrollTop});
    });

    afterSwapHandler = /** @type {(e: any) => void} */ (function (e) {
        if (e.detail?.target?.id === "task-log-modal-anchor") {
            const modalEl = dom.taskMonitorModal();
            if (modalEl?.dataset) {
                activeJobId = String(modalEl.dataset.jobId || "");
            }
            log.debug("Modal-anchor swap finished.", {
                isMonitorModal: Boolean(modalEl),
                modalCount: document.querySelectorAll("#task-monitor-modal").length,
                activeJobId: String(activeJobId || ""),
            });
            bindGlobalTaskProgressBridge();
            if (modalEl) {
                fitUnitNames(modalEl);
            }
        }
        if (!(e.detail?.target?.id === "task-monitor-inner")) {
            return;
        }

        const inner = dom.taskMonitorInner();
        const rows = listRows();
        const modal = dom.taskMonitorModal();
        const jobId = modal?.dataset ? String(modal.dataset.jobId || "") : "";
        const state = getQueryState(jobId);
        if (state) {
            notePace(state);
        }
        markPendingRestores();
        if (rows && jobId) {
            rows.scrollTop = Number(scrollState[jobId]) || 0;
            const anchor = scrollAnchors[jobId];
            const anchorRow = anchor && !state?.following
                ? rows.querySelector(`[data-media-file-id="${CSS.escape(anchor.mediaFileId)}"]`)
                : null;
            if (anchor && anchorRow) {
                rows.scrollTop += anchorRow.getBoundingClientRect().top - rows.getBoundingClientRect().top - anchor.offset;
            }
            if (state?.following) {
                const id = Number(rows.dataset.currentMediaFileId || 0);
                const current = id > 0 ? rows.querySelector(`[data-media-file-id="${id}"]`) : null;
                if (current) {
                    const bounds = current.getBoundingClientRect();
                    rows.scrollTop += bounds.top - rows.getBoundingClientRect().top - (rows.clientHeight - bounds.height) / 2;
                }
                followedScrollTop = rows.scrollTop;
            }
        }

        if (state) {
            const meta = dom.taskMonitorPageMeta();
            if (meta) {
                state.page = Math.max(1, Number(meta.dataset.page || state.page || 1));
                state.pageSize = Math.max(0, Math.min(500, Number(meta.dataset.pageSize || state.pageSize || 0)));
            }
            renderLiveIndicator(state);
        }

        applySettledProgress();
        if (inner) {
            fitUnitNames(inner);
        }

        const progressRoot = dom.taskMonitorProgress();
        if (progressRoot) {
            const swappedStatus = String(progressRoot.getAttribute("data-job-status") || "").toLowerCase();
            const stillActive = swappedStatus === "queued" || swappedStatus === "starting" || swappedStatus === "running" || swappedStatus === "cancel_requested";
            const cancelBtn = dom.taskMonitorCancelBtn();
            if (cancelBtn) {
                cancelBtn.style.display = stillActive ? "" : "none";
            }
        }

        log.debug("Monitor inner swap finished.", {jobId, rowCount: document.querySelectorAll("#task-monitor-inner .task-monitor-row").length, scrollTop: inner?.scrollTop ?? null});
        log.debug("inner swap finished", {jobId, rowCount: document.querySelectorAll("#task-monitor-inner .task-monitor-row").length, hasRows: hasRows()});
    });

    afterRequestHandler = /** @type {(e: any) => void} */ (function (e) {
        const path = (e.detail?.pathInfo?.requestPath) || (e.detail?.requestConfig?.path) || "";
        const targetId = e.detail?.target?.id ?? "";
        if (targetId === "task-log-modal-anchor" && path !== "") {
            pendingModalLoads = Math.max(0, pendingModalLoads - 1);
            log.debug("Modal-anchor request completed.", {path, successful: Boolean(e.detail?.successful), failed: Boolean(e.detail?.failed), statusCode: e.detail?.xhr?.status ?? null, pendingModalLoads});
        }
        const btn = e.detail?.elt || e.target;
        if (btn?.id === "task-monitor-cancel-btn" && e.detail?.successful) {
            btn.textContent = "Canceling...";
            btn.disabled = true;
            requestRefresh();
        }
        if (e.detail?.target?.id === "task-monitor-inner") {
            log.debug("inner request completed", {successful: Boolean(e.detail?.successful), failed: Boolean(e.detail?.failed), statusCode: e.detail?.xhr?.status ?? null});
            if (e.detail?.xhr === refreshXhr) {
                refreshXhr = null;
                if (refreshPending) {
                    refreshPending = false;
                    scheduleCoalescedRefresh("pending-live-update");
                }
            }
        }
    });

    beforeSwapHandler = /** @type {(e: any) => void} */ (function (e) {
        if (e.detail?.target?.id === "task-log-modal-anchor") {
            const existingMonitor = dom.taskMonitorModal();
            if (!existingMonitor) {
                return;
            }
            destroyTaskMonitorModal(/** @type {HTMLElement} */ (existingMonitor), "beforeSwap");
            log.debug("Monitor modal cleaned before anchor swap.", {modalCountAfterCleanup: document.querySelectorAll("#task-monitor-modal").length});
            return;
        }
        const path = (e.detail?.pathInfo?.requestPath) || (e.detail?.requestConfig?.path) || "";
        if (path.indexOf("/partials/task-monitor/") === 0 && path.indexOf("/files") > 0) {
            // Reject the whole response before HTMX applies its out-of-band outcome chips.
            if (destroying || !dom.taskMonitorModal() || e.detail?.xhr !== refreshXhr
                || refreshModals.get(e.detail.xhr) !== dom.taskMonitorModal()) {
                e.preventDefault();
                return;
            }
            if (e.detail?.shouldSwap !== false) {
                patchFilesPull(e.detail);
            }
        }
    });

    sendAbortHandler = /** @type {(e: any) => void} */ (function (e) {
        const path = (e.detail?.pathInfo?.requestPath) || (e.detail?.requestConfig?.path) || "";
        const targetId = e.detail?.target?.id ?? "";
        if (targetId !== "task-log-modal-anchor") {
            return;
        }
        pendingModalLoads = Math.max(0, pendingModalLoads - 1);
        log.debug("Modal-anchor request aborted.", {path, pendingModalLoads});
    });

    responseErrorHandler = /** @type {(e: any) => void} */ (function (e) {
        const path = (e.detail?.pathInfo?.requestPath) || (e.detail?.requestConfig?.path) || "";
        const targetId = e.detail?.target?.id ?? "";
        if (targetId !== "task-log-modal-anchor") {
            return;
        }
        pendingModalLoads = Math.max(0, pendingModalLoads - 1);
        log.debug("Modal-anchor response error.", {path, statusCode: e.detail?.xhr?.status ?? null, pendingModalLoads});
    });

    document.body.addEventListener("htmx:beforeRequest", beforeRequestHandler);
    document.body.addEventListener("htmx:beforeSwap", beforeSwapHandler);
    document.body.addEventListener("htmx:afterSwap", afterSwapHandler);
    document.addEventListener("htmx:afterRequest", afterRequestHandler);
    document.addEventListener("htmx:sendAbort", sendAbortHandler);
    document.addEventListener("htmx:responseError", responseErrorHandler);
}

/** Elements a script builds the inside of, such as a retry's button, which a pull leaves to that script. */
const MORPH_OPTIONS = {opaque: "[data-combo], [data-combo-ref], [data-retried]"};

/**
 * Applies a file list pull by patching the monitor in place rather than replacing it.
 *
 * The out-of-band parts patch the element of their id and the rest patches the list, so a
 * row, a cause or a count that did not change keeps its node. A reader's selection in an
 * error's text and an opened fold survive the pull. HTMX then swaps nothing, and its
 * afterSwap still runs on the list for the scroll and paging bookkeeping.
 *
 * Each out-of-band part is announced first as HTMX announces one, with `htmx:oobBeforeSwap`, and
 * a part a listener refuses is left as it is. A confirmed request shields the region its button
 * is in that way until its answer arrives, as app/htmx-confirm says, and the pull that the stop
 * of a dry run starts would otherwise turn Run for Real into Open Task before Run for Real hears
 * its answer, so the monitor would stay on the stopped dry run.
 *
 * @param {{serverResponse?: string, swapOverride?: string}} detail The beforeSwap detail.
 */
function patchFilesPull(detail) {
    const inner = dom.taskMonitorInner();
    if (!inner) {
        return;
    }
    const template = document.createElement("template");
    template.innerHTML = String(detail.serverResponse || "");
    const fragment = template.content;
    for (const part of Array.from(fragment.querySelectorAll("[hx-swap-oob]"))) {
        part.remove();
        part.removeAttribute("hx-swap-oob");
        const live = part.id !== "" ? document.getElementById(part.id) : null;
        if (live && live.tagName === part.tagName && mayPatch(live, part)) {
            morphElement(live, part, MORPH_OPTIONS);
            window.htmx?.process(live.isConnected ? live : part);
        }
    }
    morphChildren(inner, fragment, MORPH_OPTIONS);
    window.htmx?.process(inner);
    detail.serverResponse = "";
    detail.swapOverride = "none";
}

/**
 * Whether no listener refuses the out-of-band part `part` for the element `live`, which
 * `htmx:oobBeforeSwap` asks with the detail HTMX gives it.
 *
 * @param {Element} live
 * @param {Element} part
 * @returns {boolean}
 */
function mayPatch(live, part) {
    const detail = {target: live, fragment: part, shouldSwap: true};
    live.dispatchEvent(new CustomEvent("htmx:oobBeforeSwap", {bubbles: true, detail}));

    return detail.shouldSwap !== false;
}

/**
 * Whether the reader has text selected in the file list or the failures box, which a live
 * pull would disturb.
 */
function selectingInList() {
    const selection = window.getSelection?.();
    if (!selection || selection.isCollapsed || selection.rangeCount === 0) {
        return false;
    }
    const inList = (/** @type {Node | null} */ node) => {
        const element = node instanceof Element ? node : node?.parentElement;
        return Boolean(element?.closest("#task-monitor-inner, #tm-failures"));
    };
    return inList(selection.anchorNode) || inList(selection.focusNode);
}

// The shared Mercure stream.

/** Names this modal's topics on the shared stream, so they can be withdrawn on close. */
const STREAM_TOPIC_KEY = "task-monitor";

/**
 * Registers this modal's listeners on the browser's one Mercure connection and names the
 * per-job topics it needs.
 *
 * The topics are read out of the subscribe URL the partial rendered, so MercureTopics on the
 * server stays the only place a topic string is spelled. They are withdrawn again on close,
 * because the server suppresses a publish to a topic nobody subscribes to and a topic left
 * behind would keep a finished job publishing per-file events to nobody.
 *
 * @param {string} mercureUrl
 */
function startFileStream(mercureUrl) {
    stopFileStream();
    if (!mercureUrl) {
        return;
    }
    log.debug("file-update stream", {mercureUrl});
    addMercureTopicsFromUrl(STREAM_TOPIC_KEY, mercureUrl);

    const TASK_FILE_UPDATED = events().TASK_FILE_UPDATED || "task.file.updated";
    const TASK_FILES_DISCOVERED = events().TASK_FILES_DISCOVERED || "task.files.discovered";
    const FILE_STATUS = events().FILE_STATUS || "file.status";

    streamListenerOffs.push(onMercureEvent(TASK_FILE_UPDATED, function (event) {
        try {
            const payload = typeof event.data === "string" ? JSON.parse(event.data) : event.data;
            if (!payload?.media_file_id) {
                return;
            }
            const evJobId = String(payload.task_job_id || "");
            if (evJobId !== String(activeJobId || "")) {
                return;
            }
            log.debug("file updated", {mediaFileId: payload.media_file_id, status: payload.status});

            if (Number(payload.media_file_id) < 1) {
                return;
            }

            // A run that reports by season or title pulls when a unit changes, not for each file.
            if (listsUnits()) {
                return;
            }
            // The server keeps filename order and applies outcome tabs after a status change.
            scheduleCoalescedRefresh("file-updated");
        } catch { /* ignore */
        }
    }));

    streamListenerOffs.push(onMercureEvent(TASK_FILES_DISCOVERED, function (event) {
        try {
            const payload = typeof event.data === "string" ? JSON.parse(event.data) : event.data;
            if (!payload || !Array.isArray(payload.media_file_ids)) {
                return;
            }
            const evJobId = String(payload.task_job_id || "");
            if (evJobId !== String(activeJobId || "")) {
                return;
            }

            // One pull rather than one fetch per id. A large discovery batch otherwise issues
            // hundreds of parallel row requests that then append blind, and where the new rows
            // belong is the server's decision.
            log.debug("files discovered batch received", {count: payload.media_file_ids.length, jobId: evJobId});
            scheduleCoalescedRefresh("files-discovered");
        } catch { /* ignore */
        }
    }));

    // The batched statuses that change nothing, which a deferred-resolution flush emits at
    // about 100 skipped or evaluated rows per event. The answer is a discovery batch's answer:
    // one coalesced pull rather than a row fetch per id.
    //
    // The job id has to match. The stream is shared with the page's own subscriptions, where
    // a scan publishes a file.status that names its run as scan_job_id, and treating a missing
    // task_job_id as this job's would pull the whole monitor on every scan flush.
    streamListenerOffs.push(onMercureEvent(FILE_STATUS, function (event) {
        try {
            const payload = typeof event.data === "string" ? JSON.parse(event.data) : event.data;
            if (!payload || !Array.isArray(payload.file_ids)) {
                return;
            }
            const evJobId = String(payload.task_job_id || "");
            if (evJobId !== String(activeJobId || "")) {
                return;
            }
            log.debug("file status batch received", {count: payload.file_ids.length, status: payload.status, jobId: evJobId});
            if (listsUnits()) {
                return;
            }
            scheduleCoalescedRefresh("file-status-batch");
        } catch { /* ignore */
        }
    }));

    // A season or title changed its state or its counts, as when its first file starts or its
    // last ends, which a run that reports by one announces in place of each file's event.
    const TASK_UNIT_UPDATED = events().TASK_UNIT_UPDATED || "task.unit.updated";
    streamListenerOffs.push(onMercureEvent(TASK_UNIT_UPDATED, function (event) {
        try {
            const payload = typeof event.data === "string" ? JSON.parse(event.data) : event.data;
            if (String(payload?.task_job_id || "") !== String(activeJobId || "")) {
                return;
            }
            log.debug("unit updated", {unitId: payload.unit_id, state: payload.state});
            scheduleCoalescedRefresh("unit-updated");
        } catch { /* ignore */
        }
    }));

    // A reconnect replays nothing, so the authoritative pull runs again once the connection
    // is back. It is coalesced, so at most one trailing pull rides the shared timer and a
    // flapping hub cannot trigger a full pull per reconnect.
    streamListenerOffs.push(onMercureOpen(function () {
        // Init has already requested a pull. Pulling again here on a finished job with no
        // file swaps the empty-state illustration for a different one, so this pulls only
        // while the inner is still the loading placeholder.
        const inner = document.getElementById("task-monitor-inner");
        if (inner?.querySelector("#tmr-loading")) {
            log.debug("stream open; inner still loading, scheduling pull");
            scheduleCoalescedRefresh("stream-open");
        } else {
            log.debug("stream open; inner already populated, skipping pull");
        }
    }));
}

/** Withdraws this modal's listeners and topics from the shared stream. */
function stopFileStream() {
    streamListenerOffs.forEach((off) => off());
    streamListenerOffs = [];
    removeMercureTopics(STREAM_TOPIC_KEY);
}

// The public API, which main.js attaches to window.mediaUi.

/**
 * @param {string | number} jobId
 * @param {string} mercureUrl
 */
function initTaskMonitor(jobId, mercureUrl) {
    document.body.style.overflow = "hidden";

    // Reset the per-instance state. The progress listener is unbound rather than flagged as
    // uninstalled, because clearing the flag orphans the old handler, whose reference is then
    // overwritten, so every reopen stacks another listener that can never be removed.
    // Unbinding here keeps init idempotent even where a previous close skipped its teardown.
    if (taskProgressHandlerInstalled && taskProgressHandler) {
        window.removeEventListener("task-progress-event", /** @type {(e: Event) => void} */ (taskProgressHandler));
        taskProgressHandlerInstalled = false;
    }
    terminalRefreshFired = false;
    lastInFlightMediaFileId = "";
    paceSamples = [];
    followedScrollTop = 0;
    activeJobId = String(jobId || "");
    configureDebugChannel();

    log.debug("modal initialized", {activeJobId});
    log.debug("Monitor modal rendered.", {
        jobId: activeJobId,
        modalCount: document.querySelectorAll("#task-monitor-modal").length,
        streamContainerCount: document.querySelectorAll("#task-monitor-stream").length,
        streamMode: "global-mercure-task-progress-event",
    });

    const modal = dom.taskMonitorModal();
    if (modal instanceof HTMLElement) {
        monitorEscapeLayer = pushLayer({element: modal, dismiss: () => closeTaskMonitorModal("escape")});
    }

    applySidePanelPreference();
    applyViewPreferences();
    applyFailuresPreference();
    installStaticGlobals();
    installHtmxHooks();
    installListScrollWatch();
    bindGlobalTaskProgressBridge();
    startFileStream(mercureUrl);
    // The first paint does not depend on the hub being reachable.
    requestRefresh();
    installFallbackPoll();
}

// The globals and the per-row helpers. They live in the module, so they register once and no
// listener piles up across the refreshes.

/** Applies the settled progress on an inner swap, where a terminal status is 100 percent. */
function applySettledProgress() {
    const progressRoot = dom.taskMonitorProgress();
    const pctEl = dom.taskMonitorProgressPct();
    if (!progressRoot || !pctEl) {
        return;
    }
    const status = String(progressRoot.getAttribute("data-job-status") || "").toLowerCase();
    let nextPercent = Number(progressRoot.getAttribute("data-server-percent") || "0");
    if (!Number.isFinite(nextPercent)) {
        nextPercent = 0;
    }
    // This is the rule the server and applyProgressFromMercure use: only a completed job
    // is forced to 100, and a failed or canceled one keeps its real progress.
    if (status === "completed" || status === "completed_with_errors") {
        nextPercent = 100;
    }
    updateResultsLink(status);
    nextPercent = Math.max(0, Math.min(100, nextPercent));
    pctEl.textContent = String(nextPercent) + "%";
}

let staticGlobalsInstalled = false;

function installStaticGlobals() {
    if (staticGlobalsInstalled) {
        return;
    }
    staticGlobalsInstalled = true;

    // A live pull held back while the reader selected text runs once the selection is gone.
    document.addEventListener("selectionchange", function () {
        if (refreshPending && refreshXhr === null && !destroying && dom.taskMonitorModal() && !selectingInList()) {
            scheduleCoalescedRefresh("selection-cleared");
        }
    });

    // The per-page combo, bound with one listener, idempotently.
    document.addEventListener("change", function (e) {
        if (e.target && /** @type {HTMLInputElement} */ (e.target).name === "page_size") {
            setPageSize(/** @type {HTMLInputElement} */ (e.target).value);
        }
    });
}

/**
 * @param {string} [reason]
 */
function closeTaskMonitorModal(reason) {
    configureDebugChannel();
    const modal = dom.taskMonitorModal();
    if (modal) {
        destroyTaskMonitorModal(/** @type {HTMLElement} */ (modal), reason || "close");
    }
    document.body.style.overflow = "auto";
    log.debug("Monitor modal closed.", {
        reason: String(reason || "unknown"),
        modalCountAfterClose: document.querySelectorAll("#task-monitor-modal").length,
        streamContainerCountAfterClose: document.querySelectorAll("#task-monitor-stream").length,
    });
}

/**
 * @param {HTMLElement} modal
 * @param {string} [reason]
 */
function destroyTaskMonitorModal(modal, reason) {
    if (!modal?.isConnected) {
        return;
    }
    monitorEscapeLayer?.release();
    monitorEscapeLayer = null;

    destroying = true;
    refreshXhr = null;
    refreshPending = false;
    const inner = dom.taskMonitorInner();
    if (inner) {
        window.htmx?.trigger(inner, "htmx:abort");
    }

    if (refreshTimer !== null) {
        window.clearTimeout(refreshTimer);
        refreshTimer = null;
    }

    if (fallbackPollTimer !== null) {
        window.clearInterval(fallbackPollTimer);
        fallbackPollTimer = null;
    }

    if (searchTimer !== null) {
        window.clearTimeout(searchTimer);
        searchTimer = null;
    }
    if (listScrollHandler !== null) {
        dom.taskMonitorStream()?.removeEventListener("scroll", listScrollHandler, true);
        listScrollHandler = null;
    }
    closeFilesMenus();

    stopFileStream();

    if (taskProgressHandlerInstalled) {
        window.removeEventListener("task-progress-event", /** @type {(e: Event) => void} */ (taskProgressHandler));
        taskProgressHandlerInstalled = false;
    }

    if (hooksInstalled) {
        if (beforeRequestHandler) {
            document.body.removeEventListener("htmx:beforeRequest", beforeRequestHandler);
        }
        if (beforeSwapHandler) {
            document.body.removeEventListener("htmx:beforeSwap", beforeSwapHandler);
        }
        if (afterSwapHandler) {
            document.body.removeEventListener("htmx:afterSwap", afterSwapHandler);
        }
        if (afterRequestHandler) {
            document.removeEventListener("htmx:afterRequest", afterRequestHandler);
        }
        if (sendAbortHandler) {
            document.removeEventListener("htmx:sendAbort", sendAbortHandler);
        }
        if (responseErrorHandler) {
            document.removeEventListener("htmx:responseError", responseErrorHandler);
        }
        hooksInstalled = false;
    }

    let cleanupMode = "dom-remove";
    try {
        if (window.htmx && typeof window.htmx.remove === "function") {
            window.htmx.remove(modal);
            cleanupMode = "htmx-remove";
        } else {
            modal.remove();
        }
    } catch {
        try {
            modal.remove();
        } catch {
        }
    }

    // Drop this job's per-instance state, because both maps otherwise grow for the life of
    // the page. Reopening a monitor starts at the first page with a fresh scroll position.
    if (activeJobId !== "") {
        delete scrollState[activeJobId];
        delete queryState[activeJobId];
    }

    activeJobId = "";
    destroying = false;

    log.debug("Monitor modal destroy executed.", {reason: String(reason || "unknown"), cleanupMode, modalCountAfterDestroy: document.querySelectorAll("#task-monitor-modal").length});
}

// The pagination and filter helpers, which task-monitor-files.php calls.
/**
 * @param {number} delta
 * @param {boolean} [relative]
 */
function setPage(delta, relative) {
    const modal = dom.taskMonitorModal();
    const state = getQueryState(modal?.dataset?.jobId ?? "");
    if (!state) {
        return;
    }
    let next = Number(delta || 0);
    if (!Number.isFinite(next)) {
        return;
    }
    if (relative) {
        next = Number(state.page || 1) + next;
    }
    state.page = Math.max(1, Math.floor(next));
    state.following = false;
    renderLiveIndicator(state);
    requestRefresh();
}

/** The list's scroll container, which every pull replaces. */
function listRows() {
    return document.getElementById("tm-rows");
}

/**
 * Names the first row whose bottom edge is inside the list's view, with its offset from the
 * list's top edge.
 *
 * @param {HTMLElement} rows
 * @returns {{mediaFileId: string, offset: number} | null}
 */
function topVisibleRow(rows) {
    const top = rows.getBoundingClientRect().top;
    for (const row of rows.querySelectorAll(".task-monitor-row[data-media-file-id]:not([data-media-file-id=''])")) {
        const bounds = row.getBoundingClientRect();
        if (bounds.bottom > top) {
            return {mediaFileId: String(/** @type {HTMLElement} */ (row).dataset.mediaFileId), offset: bounds.top - top};
        }
    }
    return null;
}

/** Whether a row's Files menu is open. */
function filesMenuOpen() {
    return document.querySelector("#task-monitor-modal .tmr-files-panel:not([hidden])") !== null;
}

function liveIndicator() {
    return document.getElementById("tm-live");
}

/**
 * Notes how many files the run has finished at this pull, and stops following when the run
 * finishes them faster than FOLLOW_MAX_FILES_PER_SECOND over the last stretch. A person who
 * chose to follow again after that keeps following.
 *
 * @param {{following: boolean, tooFast?: boolean, followChosen?: boolean}} state
 */
function notePace(state) {
    const done = Number(dom.taskMonitorProgress()?.getAttribute("data-done") ?? NaN);
    if (!Number.isFinite(done)) {
        return;
    }
    const now = Date.now();
    paceSamples = paceSamples.filter((sample) => now - sample.at <= FOLLOW_PACE_WINDOW_MS && sample.done <= done);
    paceSamples.push({at: now, done});
    const first = paceSamples[0];
    const span = now - first.at;
    if (!state.following || state.followChosen || span < FOLLOW_PACE_MIN_SPAN_MS) {
        return;
    }
    if ((done - first.done) / (span / 1000) > FOLLOW_MAX_FILES_PER_SECOND) {
        state.following = false;
        state.tooFast = true;
        log.debug("stopped following: the run finishes files faster than they can be read", {done, span});
        renderLiveIndicator(state);
    }
}

/**
 * Shows whether the list is following the run, and, when it stopped by itself, why.
 *
 * @param {{following: boolean, tooFast?: boolean}} state
 */
function renderLiveIndicator(state) {
    const live = liveIndicator();
    if (!live) {
        return;
    }
    const status = dom.taskMonitorProgress()?.getAttribute("data-job-status") || "";
    live.hidden = ["completed", "completed_with_errors", "failed", "canceled"].includes(status);
    live.dataset.state = state.following ? "live" : "paused";
    live.setAttribute("aria-pressed", state.following ? "true" : "false");
    live.querySelector("[data-live-dot]")?.classList.toggle("state-dot--muted", !state.following);
    const label = live.querySelector("[data-live-label]");
    if (label) {
        label.textContent = state.following ? "Following Live" : "Follow Live";
    }
    const tooFast = !state.following && state.tooFast === true;
    live.dataset.tooltip = state.following
        ? "The list follows the file being processed when it matches the filters. Click to stop following."
        : tooFast
            ? "The run finishes files faster than they can be read, so the list stopped following. Click to follow again."
            : "Resume following the file being processed";
    const note = document.querySelector("#task-monitor-modal [data-live-note]");
    if (note instanceof HTMLElement) {
        note.hidden = live.hidden || !tooFast;
    }
}

/**
 * Pauses following when the reader scrolls away from the current file.
 *
 * `scroll` does not bubble, so the watch is a capturing listener on the stream container,
 * which outlives the rows each pull replaces.
 */
function installListScrollWatch() {
    const stream = dom.taskMonitorStream();
    if (!stream || listScrollHandler !== null) {
        return;
    }
    listScrollHandler = function (event) {
        const target = /** @type {HTMLElement | null} */ (event.target);
        if (!target || target.id !== "tm-rows") {
            return;
        }
        const state = getQueryState(activeJobId);
        if (!state) {
            return;
        }
        if (state.following && Math.abs(target.scrollTop - followedScrollTop) > FOLLOW_SCROLL_SLACK_PX) {
            state.following = false;
            state.tooFast = false;
            renderLiveIndicator(state);
        }
    };
    stream.addEventListener("scroll", listScrollHandler, true);
}

/**
 * Selects an outcome tab. The tab shows as selected at once, and the list follows when the
 * pull lands.
 *
 * @param {string} tab
 */
function setTab(tab) {
    const state = getQueryState(activeJobId);
    if (!state) {
        return;
    }
    state.tab = String(tab || "all");
    state.page = 1;
    state.following = true;
    document.querySelectorAll("#tm-tabs [data-tab]").forEach((button) => {
        const current = /** @type {HTMLElement} */ (button).dataset.tab === state.tab;
        button.classList.toggle("is-active", current);
        button.setAttribute("aria-selected", current ? "true" : "false");
    });
    renderLiveIndicator(state);
    requestRefresh();
}

/**
 * Opens or closes a season's or title's row, which lists its files while it is open. The pull
 * names the open rows, so a live pull keeps them open.
 *
 * @param {HTMLElement} button
 */
function toggleUnit(button) {
    const state = getQueryState(activeJobId);
    const unitId = Number(button.dataset.unitId || 0);
    if (!state || unitId < 1) {
        return;
    }
    const open = button.getAttribute("aria-expanded") !== "true";
    if (open) {
        state.openUnits.add(unitId);
    } else {
        state.openUnits.delete(unitId);
    }
    button.setAttribute("aria-expanded", open ? "true" : "false");
    button.closest(".tmr-unit")?.classList.toggle("is-open", open);
    requestRefresh();
}

/**
 * Whether the open monitor lists the seasons or titles of a run that reports by one, whose rows a
 * unit event updates, so the events of each of its files pull nothing.
 *
 * @returns {boolean}
 */
function listsUnits() {
    const unit = String(document.getElementById("tm-rows")?.dataset.reportUnit || "file");
    return unit !== "" && unit !== "file";
}

/** Runs the search once typing pauses, from the first page. */
function scheduleSearch() {
    if (searchTimer !== null) {
        window.clearTimeout(searchTimer);
    }
    searchTimer = window.setTimeout(function () {
        searchTimer = null;
        const state = getQueryState(activeJobId);
        if (state) {
            state.page = 1;
        }
        requestRefresh();
    }, SEARCH_DEBOUNCE_MS);
}

/**
 * Turns following on or off. Following on, the list follows the current file across the
 * alphabetical list and its pages. A person who follows again after the list stopped by itself
 * keeps following, whatever the pace.
 */
function followLive() {
    const state = getQueryState(activeJobId);
    if (!state) {
        return;
    }
    if (state.following) {
        state.following = false;
        state.tooFast = false;
        renderLiveIndicator(state);
        return;
    }
    state.followChosen = state.followChosen || state.tooFast === true;
    state.tooFast = false;
    state.page = 1;
    state.following = true;
    renderLiveIndicator(state);
    requestRefresh();
}

/**
 * Reads the remembered side panel state. Storage can be unavailable, in which case the
 * panel is shown.
 *
 * @returns {boolean}
 */
function sidePanelHidden() {
    try {
        return window.localStorage.getItem(SIDE_PANEL_KEY) === "hidden";
    } catch {
        return false;
    }
}

/**
 * Shows or hides the side panel, for either kind of run. A panel that covers the list keeps the
 * list inert and is the layer Escape closes.
 *
 * @param {boolean} hidden
 */
function renderSidePanel(hidden) {
    const content = document.querySelector("#task-monitor-modal .task-monitor-content");
    const panel = document.getElementById("tm-side");
    const toggle = document.getElementById("tm-side-toggle");
    const hadFocus = panel?.contains(document.activeElement) === true;
    content?.classList.toggle("is-side-hidden", hidden);
    if (toggle) {
        toggle.setAttribute("aria-pressed", hidden ? "false" : "true");
        toggle.dataset.tooltip = hidden ? "Show the run info" : "Hide the run info";
    }

    const covers = !hidden && sidePanelCovers();
    const list = content?.querySelector(".tm-main");
    if (list instanceof HTMLElement) {
        list.inert = covers;
    }
    sidePanelLayer?.release();
    sidePanelLayer = covers && panel ? pushLayer({element: panel, dismiss: () => renderSidePanel(true), returnFocus: toggle}) : null;
    if (hidden && hadFocus) {
        toggle?.focus();
    }
}

/**
 * Whether the window is in the Narrow tier, where the side panel slides over the list rather
 * than standing beside it.
 *
 * @returns {boolean}
 */
function sidePanelCovers() {
    return typeof window.matchMedia === "function" && window.matchMedia("(width < 960px)").matches;
}

/**
 * Applies the remembered side panel state when a monitor opens. A panel that would cover the
 * list starts hidden.
 */
function applySidePanelPreference() {
    renderSidePanel(sidePanelCovers() || sidePanelHidden());
}

/**
 * Hides a side panel that covers the list on a click beside it. A click on the backdrop closes
 * the panel alone and leaves the monitor open.
 *
 * @param {Event} event
 */
function hideCoverOnClickBeside(event) {
    const target = event.target;
    if (!sidePanelLayer?.isOpen() || !(target instanceof Element)) {
        return;
    }
    const modal = target.closest("#task-monitor-modal");
    if (!modal || target.closest("#tm-side, #tm-side-toggle")) {
        return;
    }
    renderSidePanel(true);
    document.getElementById("tm-side-toggle")?.focus();
    if (target === modal) {
        event.stopPropagation();
    }
}

document.addEventListener("click", hideCoverOnClickBeside, true);
if (typeof window.matchMedia === "function") {
    window.matchMedia("(width < 960px)").addEventListener("change", applySidePanelPreference);
}

/**
 * Reads one row view toggle. Storage can be unavailable, in which case it takes its
 * default: Details on, the others off.
 *
 * @param {string} name
 * @returns {boolean}
 */
function viewToggleOn(name) {
    const toggle = VIEW_TOGGLES[/** @type {keyof typeof VIEW_TOGGLES} */ (name)];
    if (!toggle) {
        return false;
    }
    try {
        const stored = window.localStorage.getItem(toggle.key);
        return stored === null ? toggle.defaultOn : stored === "on";
    } catch {
        return toggle.defaultOn;
    }
}

/**
 * Applies the remembered row view toggles to the modal and to their switches.
 */
function applyViewPreferences() {
    const content = document.querySelector("#task-monitor-modal .task-monitor-content");
    for (const [name, toggle] of Object.entries(VIEW_TOGGLES)) {
        const on = viewToggleOn(name);
        content?.classList.toggle(toggle.className, on);
        const input = /** @type {HTMLInputElement | null} */ (document.querySelector(`[data-view-toggle="${name}"]`));
        if (input) {
            input.checked = on;
        }
    }
}

/**
 * Turns a row view toggle on or off from its switch, and remembers it.
 *
 * @param {HTMLInputElement} input
 */
function setViewToggle(input) {
    const name = String(input.dataset.viewToggle || "");
    const toggle = VIEW_TOGGLES[/** @type {keyof typeof VIEW_TOGGLES} */ (name)];
    if (!toggle) {
        return;
    }
    try {
        window.localStorage.setItem(toggle.key, input.checked ? "on" : "off");
    } catch {
        // The toggle still applies to this monitor. Only the memory of it is lost.
    }
    document.querySelector("#task-monitor-modal .task-monitor-content")?.classList.toggle(toggle.className, input.checked);
}

/** Closes every open Files menu and releases it from the menu controller. */
function closeFilesMenus() {
    document.querySelectorAll(".tmr-files-panel:not([hidden])").forEach((menu) => {
        menu.hidden = true;
        const button = document.querySelector(`[aria-controls="${CSS.escape(menu.id)}"]`);
        button?.setAttribute("aria-expanded", "false");
        menu.closest(".tmr-row")?.classList.remove("has-open-menu");
    });
    filesMenuEscapeLayer?.release();
    filesMenuEscapeLayer = null;
    if (refreshPending && refreshXhr === null) {
        refreshPending = false;
        scheduleCoalescedRefresh("files-menu-closed");
    }
}

/**
 * Opens or closes a row's Files menu. One menu is open at a time.
 *
 * Escape closes the menu and nothing else, and the monitor around it stays open.
 *
 * @param {HTMLElement} button
 */
function toggleFilesMenu(button) {
    const menu = document.getElementById(String(button.getAttribute("aria-controls") || ""));
    if (!menu) {
        return;
    }
    const opening = menu.hidden;
    closeFilesMenus();
    if (!opening) {
        return;
    }
    menu.hidden = false;
    button.setAttribute("aria-expanded", "true");
    menu.closest(".tmr-row")?.classList.add("has-open-menu");

    // The menu controller closes any other open menu and closes this one on a click outside
    // it and its button.
    filesMenuEscapeLayer = openMenu({element: menu, anchor: button, dismiss: closeFilesMenus, returnFocus: button});
}

/**
 * Shows or folds the Scope card's paths past the first few. They continue the list above the
 * toggle, and the toggle names what a click does next.
 *
 * @param {HTMLElement} button
 */
function toggleScopePaths(button) {
    const list = document.getElementById(String(button.getAttribute("aria-controls") || ""));
    if (!list) {
        return;
    }
    const open = list.hidden;
    list.hidden = !open;
    button.setAttribute("aria-expanded", open ? "true" : "false");
    button.textContent = String((open ? button.dataset.hideLabel : button.dataset.showLabel) || button.textContent);
}

/** Where the failures box's hidden causes are remembered, per browser. */
const FAILURES_COLLAPSED_KEY = "taskMonitor.failuresCollapsed";

/** Applies the remembered state of the failures box's causes list. */
function applyFailuresPreference() {
    let stored = null;
    try {
        stored = window.localStorage.getItem(FAILURES_COLLAPSED_KEY);
    } catch {
        stored = null;
    }
    // In the Narrow tier the causes would take the room of the files, so they start folded.
    const collapsed = stored === null ? sidePanelCovers() : stored === "1";
    document.querySelector("#task-monitor-modal .task-monitor-content")?.classList.toggle("tm-failures-collapsed", collapsed);
}

/** Shows or hides the failures box's causes. The box itself stays while any failed. */
function toggleFailures() {
    const content = document.querySelector("#task-monitor-modal .task-monitor-content");
    if (!content) {
        return;
    }
    const collapsed = !content.classList.contains("tm-failures-collapsed");
    content.classList.toggle("tm-failures-collapsed", collapsed);
    try {
        window.localStorage.setItem(FAILURES_COLLAPSED_KEY, collapsed ? "1" : "0");
    } catch {
        // The box still collapses. Only the memory of it is lost.
    }
}

/**
 * Handles the answer to a Retry: names the new task and offers to open it, or says why
 * nothing was retried. The rows are read again, so each retried row names the task that
 * retries it, and a Retry Deferred or a Read Detailed MediaInfo and Run Again button, whose
 * files have no failures box to name the task in, becomes the button that opens it.
 *
 * @param {{detail?: {successful?: boolean, elt?: Element, xhr?: {responseText: string}}}} event
 */
function handleRetryResponse(event) {
    /** @type {{ok?: boolean, data?: {job_id?: number, retried_files?: number, reads_detailed_mediainfo?: boolean, task_key?: string, target_paths?: string[]}, error?: {message?: string} | string}} */
    let body = {};
    try {
        body = JSON.parse(String(event?.detail?.xhr?.responseText || "{}"));
    } catch {
        body = {};
    }
    if (!event?.detail?.successful || body.ok !== true) {
        const error = extractErrorMessage(body, "");
        toast.error(error !== "" ? error : "The retry did not start.");
        return;
    }
    const newJobId = Number(body.data?.job_id || 0);
    queueAffectedRowsForTask(String(body.data?.task_key || ""), [], body.data?.target_paths || [], String(newJobId));
    const files = Number(body.data?.retried_files || 0);
    // A canceled run's Run Again runs the whole task again, so its answer counts no files.
    const wholeRun = typeof body.data?.retried_files !== "number";
    toast.success(body.data?.reads_detailed_mediainfo === true
        ? "Reading the Detailed MediaInfo of " + countText(files, "file", "files") + " and running the task on them again as task #" + newJobId + "."
        : wholeRun
            ? "Running again as task #" + newJobId + "."
            : "Retrying " + countText(files, "file", "files") + " as task #" + newJobId + ".");
    if (newJobId < 1) {
        return;
    }
    // The footer's button has the footer's size, as the footer draws it once the run is retried.
    const openButton = (/** @type {boolean} */ small) => {
        const open = document.createElement("button");
        open.type = "button";
        open.className = small ? "btn btn--sm btn--ghost" : "btn btn--ghost";
        open.dataset.action = "task-monitor.open-task";
        open.dataset.jobId = String(newJobId);
        open.textContent = "Open Task #" + newJobId;
        return open;
    };
    const retried = document.querySelector("#tm-failures:not([hidden]) [data-retried]");
    const clicked = event.detail?.elt;
    if (retried) {
        retried.textContent = "";
        retried.appendChild(openButton(true));
    } else if (clicked instanceof HTMLElement && clicked.closest("#task-monitor-footer")) {
        clicked.closest("#task-monitor-footer")?.querySelectorAll("[hx-post$='/retry']").forEach((button) => {
            if (button !== clicked) {
                button.remove();
            }
        });
        clicked.replaceWith(openButton(false));
    }
    scheduleCoalescedRefresh("retried");
}

/**
 * Opens another task's monitor in place of this one.
 *
 * @param {string} jobId
 */
function openTaskMonitorFor(jobId) {
    if (!jobId || !window.htmx) {
        return;
    }
    closeTaskMonitorModal("open-task");
    window.htmx.ajax("GET", "/partials/task-monitor/" + encodeURIComponent(jobId), {target: "#task-log-modal-anchor", swap: "innerHTML"});
}

/**
 * Opens the real run after a successful launch, and says so when Run for Real stopped the dry
 * run this monitor shows to start it.
 * @param {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} event
 */
function handleRunForRealResponse(event) {
    let body;
    try {
        body = JSON.parse(String(event?.detail?.xhr?.responseText || "{}"));
    } catch {
        body = {};
    }
    const newJobId = Number(body.data?.job_id || 0);
    if (!event?.detail?.successful || body.ok !== true || newJobId < 1) {
        const message = extractErrorMessage(body, "");
        toast.error(message || "The task did not start.");
        // Another tab may have run the dry run for real, so the footer is drawn again, which
        // then offers Open Task for that run. The refusal moves into the new footer with it.
        document.getElementById("task-monitor-footer")?.dispatchEvent(new CustomEvent("task-monitor-footer-refresh", {bubbles: true}));
        return;
    }
    queueAffectedRowsForTask(String(body.data?.task_key || ""), [], body.data?.target_paths || [], String(newJobId));
    const dryRunId = String(document.getElementById("task-monitor-modal")?.dataset.jobId || "");
    // The count of the files found, in the task's own unit, as the button showed it.
    const foundLabel = String(body.data?.found_label || "");
    toast.success(body.data?.stopped_dry_run === true && dryRunId !== ""
        ? "Dry run #" + dryRunId + " stopped, and task #" + newJobId + " runs it for real."
        : (foundLabel !== "" && dryRunId !== ""
            ? "Task #" + newJobId + " runs dry run #" + dryRunId + " for real on " + foundLabel + "."
            : "Task #" + newJobId + " launched with dry run turned off."));
    openTaskMonitorFor(String(newJobId));
}

/**
 * Draws the footer again once a check box of a dry run's list stored its row, so Run for Real on
 * the files it found counts the rows still checked. A refused change puts the box back as it was
 * and says why.
 * @param {HTMLInputElement} box
 * @param {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} event
 */
function handleFoundFileChosen(box, event) {
    if (!event?.detail?.successful) {
        let body;
        try {
            body = JSON.parse(String(event?.detail?.xhr?.responseText || "{}"));
        } catch {
            body = {};
        }
        box.checked = !box.checked;
        toast.error(extractErrorMessage(body, "The choice was not saved."));
    }
    document.getElementById("task-monitor-footer")?.dispatchEvent(new CustomEvent("task-monitor-footer-refresh", {bubbles: true}));
}

/**
 * Opens the undo run's monitor after a successful launch.
 * @param {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} event
 */
function handleUndoRenameResponse(event) {
    /** @type {{ok?: boolean, data?: {job_id?: number, undone_files?: number, task_key?: string, target_paths?: string[]}, error?: {message?: string} | string}} */
    let body = {};
    try {
        body = JSON.parse(String(event?.detail?.xhr?.responseText || "{}"));
    } catch {
        body = {};
    }
    const newJobId = Number(body.data?.job_id || 0);
    if (!event?.detail?.successful || body.ok !== true || newJobId < 1) {
        toast.error(extractErrorMessage(body, "The undo did not start."));
        return;
    }
    queueAffectedRowsForTask(String(body.data?.task_key || ""), [], body.data?.target_paths || [], String(newJobId));
    const files = Number(body.data?.undone_files || 0);
    toast.success("Renaming " + countText(files, "file", "files") + " back as task #" + newJobId + ".");
    openTaskMonitorFor(String(newJobId));
}

/**
 * Opens the undo run's monitor after a lock's undo launched.
 * @param {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} event
 */
function handleUndoLockResponse(event) {
    /** @type {{ok?: boolean, data?: {job_id?: number, undone_series?: number, task_key?: string, target_paths?: string[]}, error?: {message?: string} | string}} */
    let body = {};
    try {
        body = JSON.parse(String(event?.detail?.xhr?.responseText || "{}"));
    } catch {
        body = {};
    }
    const newJobId = Number(body.data?.job_id || 0);
    if (!event?.detail?.successful || body.ok !== true || newJobId < 1) {
        toast.error(extractErrorMessage(body, "The undo did not start."));
        return;
    }
    queueAffectedRowsForTask(String(body.data?.task_key || ""), [], body.data?.target_paths || [], String(newJobId));
    const series = Number(body.data?.undone_series || 0);
    toast.success("Undoing the locks of " + countText(series, "series or movie", "series and movies") + " as task #" + newJobId + ".");
    openTaskMonitorFor(String(newJobId));
}

function toggleSidePanel() {
    const content = document.querySelector("#task-monitor-modal .task-monitor-content");
    const hidden = !content?.classList.contains("is-side-hidden");
    if (sidePanelCovers()) {
        // A look at a panel that covers the list says nothing about the one beside it.
        renderSidePanel(hidden);
        if (!hidden) {
            document.getElementById("tm-side")?.focus();
        }
        return;
    }
    try {
        window.localStorage.setItem(SIDE_PANEL_KEY, hidden ? "hidden" : "shown");
    } catch {
        // The panel still toggles for this monitor. Only the memory of it is lost.
    }
    renderSidePanel(hidden);
}

/**
 * @param {number | string} size
 */
function setPageSize(size) {
    const modal = dom.taskMonitorModal();
    const state = getQueryState(modal?.dataset?.jobId ?? "");
    const parsed = Number(size);
    if (!state || !Number.isFinite(parsed) || parsed < 1) {
        return;
    }
    state.pageSize = Math.max(1, Math.min(500, Math.floor(parsed)));
    state.page = 1;
    requestRefresh();
}

/**
 * Marks each row whose restore is still running, after every swap, and forgets a restore whose
 * row the server already marks restored.
 */
function markPendingRestores() {
    pendingRestores.forEach((restore, key) => {
        if (restore.monitorJobId !== activeJobId) {
            return;
        }
        const row = document.getElementById("tmr-row-" + restore.fileId);
        if (!row) {
            return;
        }
        if (row.querySelector("[data-restored-mark]")) {
            pendingRestores.delete(key);
            return;
        }
        row.querySelectorAll(".tmr-restore-btn").forEach((button) => {
            button.setAttribute("aria-disabled", "true");
            button.removeAttribute("hx-post");
            button.setAttribute("data-tooltip", "Tabularr is restoring the original");
        });
        if (!row.querySelector("[data-restoring-mark]")) {
            const mark = document.createElement("div");
            mark.className = "tmr-mark tmr-mark--restoring";
            mark.dataset.restoringMark = "";
            mark.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> ';
            mark.append("Restoring the original");
            row.querySelector(".tmr-result")?.after(mark);
        }
    });
}

/**
 * Follows the tasks that restore an original. When one ends, the rows are read again, so
 * the row shows the server's restored mark, and a restore that did not finish says so.
 *
 * @param {string} eventJobId
 * @param {string} status
 * @returns {boolean} Whether the event belongs to a restore rather than to this monitor's run.
 */
function noteRestoreProgress(eventJobId, status) {
    let matched = false;
    pendingRestores.forEach((restore, key) => {
        if (restore.restoreJobId !== eventJobId || restore.restoreJobId === restore.monitorJobId) {
            return;
        }
        matched = true;
        if (!["completed", "completed_with_errors", "failed", "canceled"].includes(status)) {
            return;
        }
        pendingRestores.delete(key);
        if (status !== "completed") {
            toast.error("The original was not restored. Task #" + eventJobId + " says why.");
            document.querySelector("#tmr-row-" + CSS.escape(restore.fileId) + " [data-restoring-mark]")?.remove();
        }
        scheduleCoalescedRefresh("restore-finished");
    });
    return matched;
}

/**
 * Handles the response to a per-row Restore. The restore runs as its own task, so the row
 * says the restore is under way until that task ends, and then shows the server's mark.
 *
 * @param {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} event
 * @param {number} fileId
 */
function handleRestoreResponse(event, fileId) {
    if (event.detail && event.detail.successful) {
        closeFilesMenus();
        const body = parsePayload(event.detail.xhr?.responseText);
        const restoreJobId = String(body?.data?.job_id || "");
        pendingRestores.set(activeJobId + ":" + fileId, {monitorJobId: activeJobId, fileId: String(fileId), restoreJobId});
        markPendingRestores();
        toast.success("Tabularr is restoring the original file.");
        // Read the row from the server again, for a restore that ended before this answer.
        // Nothing else covers it: the fallback poll is gated on a job that has not reached a
        // terminal status, and a job that can be restored from is finished.
        scheduleCoalescedRefresh("restore");
        return;
    }

    const detail = event.detail;
    const msg = extractErrorMessage(parsePayload(detail?.xhr?.responseText), "Restore failed.");
    toast.error(msg);
}

/**
 * Handles the answer to Allow Again: says the task takes the file again, and retires the
 * button, since the rejection it lifted is gone.
 *
 * @param {HTMLElement} button
 * @param {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} event
 */
function handleAllowAgainResponse(button, event) {
    /** @type {{ok?: boolean, error?: {message?: string} | string}} */
    let body = {};
    try {
        body = JSON.parse(String(event?.detail?.xhr?.responseText || "{}"));
    } catch {
        body = {};
    }
    if (!event?.detail?.successful || body.ok !== true) {
        const error = extractErrorMessage(body, "");
        toast.error(error !== "" ? error : "The file was not allowed again.");
        return;
    }
    toast.success("The task processes this file again on its next run.");
    button.setAttribute("aria-disabled", "true");
    button.removeAttribute("hx-post");
    button.textContent = "Allowed Again";
}

registerActions({
    // Choose Where to Cut loads its dialog when it is first opened, so the page fetches it only then.
    "timeline.open-skipped": (element) => void import("app/timeline-adjust").then((timeline) => timeline.openSkippedTimeline(Number(element.dataset.jobId || 0), Number(element.dataset.fileId || 0), element)),
    "task-monitor.go-to-page": (element) => setPage(Number(element.dataset.page || 1), false),
    "task-monitor.set-tab": (element) => setTab(String(element.dataset.tab || "all")),
    "task-monitor.toggle-unit": (element) => toggleUnit(/** @type {HTMLElement} */ (element)),
    "task-monitor.search": () => scheduleSearch(),
    "task-monitor.follow-live": () => followLive(),
    "task-monitor.toggle-side": () => toggleSidePanel(),
    "task-monitor.toggle-files": (element) => toggleFilesMenu(element),
    "task-monitor.toggle-failures": () => toggleFailures(),
    "task-monitor.toggle-scope": (element) => toggleScopePaths(element),
    "task-monitor.retried": (element, event) => handleRetryResponse(
        /** @type {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} */ (event),
    ),
    "task-monitor.open-task": (element) => openTaskMonitorFor(String(element.dataset.jobId || "")),
    "task-monitor.ran-for-real": (element, event) => handleRunForRealResponse(event),
    "task-monitor.found-file-chosen": (element, event) => handleFoundFileChosen(
        /** @type {HTMLInputElement} */ (element),
        /** @type {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} */ (event),
    ),
    // Edit Options opens Run Task in the monitor's place once the dry run's options are read, and
    // closing Run Task without a launch brings this monitor back.
    "task-monitor.edit-options": (element) => void openDryRunOptions(String(element.dataset.jobId || ""), () => closeTaskMonitorModal("edit-options")),
    "task-monitor.undo-renamed": (element, event) => handleUndoRenameResponse(
        /** @type {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} */ (event),
    ),
    "task-monitor.undo-locked": (element, event) => handleUndoLockResponse(
        /** @type {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} */ (event),
    ),
    "task-monitor.view-toggle": (element) => setViewToggle(/** @type {HTMLInputElement} */ (element)),
    "task-monitor.allowed-again": (element, event) => handleAllowAgainResponse(
        /** @type {HTMLElement} */ (element),
        /** @type {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} */ (event),
    ),
    "task-monitor.restored": (element, event) => handleRestoreResponse(
        /** @type {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} */ (event),
        Number(element.dataset.fileId || 0),
    ),
});

// The names of the rows of a run that reports by season or by title.
//
// Fits the name of a season's or title's row in the task monitor, so the shortened title runs into
// where the unit is and its season, as "Learned t…: Season 01" rather than "Learned t… : Season 01".
//
// partials/task-monitor-unit.php splits the name into a head, the title, and a tail, as " in Anime
// Shows Dual: Season 01", which keeps its width while the head shrinks to an ellipsis. A browser cuts
// the head's text before the last character that does not fit beside the ellipsis and leaves the rest
// of the head's width empty, up to a character's width, between the ellipsis and the tail. So the head
// is given the width of the characters that fit and the ellipsis, measured on the page, and the
// browser's own ellipsis then ends where the tail begins.
//
// A pull patches the row's attributes back to the server's, so the monitor fits its rows again after
// each pull, and one ResizeObserver on the list fits them again when the list's width changes.

const UNIT_NAME_SELECTOR = ".tmr-name--unit";

const UNIT_NAME_ELLIPSIS = "…";

/** @type {ResizeObserver|null} */
let unitNameObserver = null;

/** @type {WeakSet<Element>} */
const unitNameLists = new WeakSet();

/**
 * The width the head takes: that of its first characters that fit with the ellipsis in `room`, up
 * to the last that is not a space, so the title reads "Strongest…" and never "Strongest …", or null
 * when the whole text fits and the head keeps its own width.
 *
 * @param {(count: number) => number} widthOf the width of the head's first `count` characters
 * @param {string} text the head's text
 * @param {number} room the width the row leaves the head
 * @param {number} ellipsisWidth the width of the ellipsis
 * @returns {number|null}
 */
export function fittedHeadWidth(widthOf, text, room, ellipsisWidth) {
    const length = text.length;
    if (widthOf(length) <= room) {
        return null;
    }
    let low = 0;
    let high = length;
    // The widths grow with the count, so the largest count that fits is found by halving.
    while (low < high) {
        const middle = Math.ceil((low + high) / 2);
        if (widthOf(middle) + ellipsisWidth <= room) {
            low = middle;
        } else {
            high = middle - 1;
        }
    }
    while (low > 0 && /\s/.test(text[low - 1])) {
        low--;
    }

    return Math.min(room, widthOf(low) + ellipsisWidth);
}

/**
 * Fits one row's name.
 *
 * @param {HTMLElement} name a `.tmr-name--unit`
 */
export function fitUnitName(name) {
    const head = /** @type {HTMLElement|null} */ (name.querySelector(":scope > .tmr-name-head"));
    const tail = /** @type {HTMLElement|null} */ (name.querySelector(":scope > .tmr-name-tail"));
    if (!head || !tail) {
        return;
    }
    head.style.removeProperty("flex");
    head.style.removeProperty("width");
    // The measured boxes are drawn sizes, which a scale animation shrinks while the monitor opens
    // without a resize to fit the row again after it, so each is divided by the row's drawn scale.
    const scale = drawnScale(name);
    // Fractions count, because a whole-pixel width would cut a title that fits to the pixel.
    const room = (name.getBoundingClientRect().width - tail.getBoundingClientRect().width) / scale;
    if (room <= 0 || head.scrollWidth <= Math.floor(room)) {
        return;
    }
    const text = firstText(head);
    if (!text) {
        return;
    }
    const range = document.createRange();
    const start = head.getBoundingClientRect().left;
    const widthOf = (/** @type {number} */ count) => {
        range.setStart(text, 0);
        range.setEnd(text, count);
        const box = range.getBoundingClientRect();

        return count === 0 ? 0 : (box.right - start) / scale;
    };
    // Half a pixel of slack, so a title the browser draws whole is never measured as cut.
    if (widthOf(text.length) <= room + 0.5) {
        return;
    }
    const width = fittedHeadWidth(widthOf, text.data, room, ellipsisWidth(head) / scale);
    if (width === null) {
        return;
    }
    // Rounded up to half a pixel, so rounding never cuts one character more than measured.
    head.style.flex = "0 0 auto";
    head.style.width = `${Math.min(room, Math.ceil(width * 2) / 2)}px`;
}

/**
 * Fits every row name under `root` and watches the list it sits in for a change of width.
 *
 * @param {ParentNode} root
 */
export function fitUnitNames(root) {
    root.querySelectorAll(UNIT_NAME_SELECTOR).forEach((node) => {
        const name = /** @type {HTMLElement} */ (node);
        fitUnitName(name);
        const list = name.closest("#tm-rows");
        if (unitNameObserver && list && !unitNameLists.has(list)) {
            unitNameLists.add(list);
            unitNameObserver.observe(list);
        }
    });
}

/** The page-level wiring of the observer and of the web font that arrives late and widens each name. */
export function initUnitNameFit() {
    if (typeof ResizeObserver === "function") {
        unitNameObserver = new ResizeObserver((entries) => entries.forEach((entry) => fitUnitNames(entry.target)));
    }
    void document.fonts?.ready.then(() => fitUnitNames(document));
}

/**
 * How many drawn pixels a pixel of the page's layout takes in `element`, which is below 1 while a
 * transform shrinks it and 1 otherwise.
 *
 * @param {HTMLElement} element
 * @returns {number}
 */
function drawnScale(element) {
    const style = getComputedStyle(element);
    let laidOut = parseFloat(style.width);
    if (style.boxSizing !== "border-box") {
        for (const side of ["paddingLeft", "paddingRight", "borderLeftWidth", "borderRightWidth"]) {
            laidOut += parseFloat(style[/** @type {any} */ (side)]) || 0;
        }
    }
    const drawn = element.getBoundingClientRect().width;

    return laidOut > 0 && drawn > 0 ? drawn / laidOut : 1;
}

/**
 * The first text node of `element`, which holds the title.
 *
 * @param {HTMLElement} element
 * @returns {Text|null}
 */
function firstText(element) {
    const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
    const node = walker.nextNode();

    return node instanceof Text && node.length > 0 ? node : null;
}

/**
 * The width of the ellipsis in the head's font, measured in a hidden copy beside it.
 *
 * @param {HTMLElement} head
 * @returns {number}
 */
function ellipsisWidth(head) {
    const probe = document.createElement("span");
    probe.textContent = UNIT_NAME_ELLIPSIS;
    probe.style.position = "absolute";
    probe.style.visibility = "hidden";
    probe.style.whiteSpace = "pre";
    head.after(probe);
    const width = probe.getBoundingClientRect().width;
    probe.remove();

    return width;
}

// The public bridge and the helpers covered by the task monitor tests.
export {
    initTaskMonitor,
    applySidePanelPreference,
    applyViewPreferences,
    handleRetryResponse,
    handleRunForRealResponse,
    handleFoundFileChosen,
    handleUndoRenameResponse,
    handleUndoLockResponse,
    handleAllowAgainResponse,
    toggleFilesMenu,
    toggleScopePaths,
    toggleSidePanel,
    setTab,
    toggleUnit,
    closeTaskMonitorModal,
    destroyTaskMonitorModal,
    setPage,
    setPageSize,
    computeEta,
    scheduleCoalescedRefresh,
    handleRestoreResponse,
};
