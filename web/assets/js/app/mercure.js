import {createLogger} from "app/debug";
import {liveUpdateLog} from "app/core";
import {applyRowStatus, laneRowForFile, trackRowScopedJobId} from "app/row-status";
import {trackFolderTaskJob} from "app/folder-task-totals";
import {handleRowMutation, refreshActiveTaskResultRows} from "app/row-mutation";
import {appState} from "app/state";
import {isScanTaskKey} from "app/media-table-scan";
import {taskKey} from "app/dom";
import {fetchTable} from "app/presets";
import {refreshTaskDashboardRegions, updateTaskWorkerPulse} from "app/task-activity-refresh";
import {onMercureEvent, onMercureOpen, startMercureStream} from "app/mercure-stream";

const log = createLogger("mercure", "Mercure connection and event delivery");

/** @type {Map<string, string>} */
const lastScanJobStatus = new Map();
/** @type {Map<string, string>} */
const lastTaskActiveState = new Map();
const ACTIVE_TASK_STATUSES = new Set(["queued", "starting", "running"]);
/** The statuses a run ends with. completed_with_errors is one, because the worker emits it last when an item failed. */
const TERMINAL_STATUSES = new Set(["completed", "completed_with_errors", "failed", "canceled"]);
const ACTIVE_STATE_CACHE_LIMIT = 500;

/**
 * Says whether this scan-family task.progress payload carries a new status.
 * @param {*} parsed the decoded task.progress payload
 * @returns {boolean}
 */
function isScanStatusTransition(parsed) {
    const jobKey = String(parsed?.task_job_id || parsed?.task_key || "");
    const status = String(parsed?.status || "").toLowerCase();
    if (jobKey === "" || status === "") {
        return true;
    }
    // A repeated queued event moves the start of a scan that waits in the queue, which only the
    // server can tell is now or later, so it always counts.
    if (status !== "queued" && lastScanJobStatus.get(jobKey) === status) {
        return false;
    }
    // A terminal status releases the key, or the entry outlives the job for the life of the
    // tab.
    if (TERMINAL_STATUSES.has(status)) {
        lastScanJobStatus.delete(jobKey);
    } else {
        lastScanJobStatus.set(jobKey, status);
    }
    return true;
}

/**
 * The detail a `scan-state-changed` event carries: whether the scan ended, which Check Files on
 * Disk reads to drop its kept answers.
 *
 * @param {*} parsed the decoded task.progress payload
 * @returns {{finished: boolean}}
 */
export function scanStateDetail(parsed) {
    return {finished: TERMINAL_STATUSES.has(String(parsed?.status || "").toLowerCase())};
}

/**
 * Says whether this event ends a run with something failed, which can raise the top bar's
 * health warning that `tasks.alert_on_failure` controls.
 *
 * Only the run's own event counts. A file's failure carries its `media_file_id` and is
 * followed by the run's end, so it would only ask the server for the badge twice.
 *
 * @param {*} parsed the decoded task.progress payload
 * @returns {boolean}
 */
function runEndedWithFailures(parsed) {
    const status = String(parsed?.status || "").toLowerCase();
    if (status !== "failed" && status !== "completed_with_errors") {
        return false;
    }

    return String(parsed?.media_file_id || "") === "";
}

/**
 * The body event a run's end raises, however it ended, after which a page that waits on a task,
 * such as a card whose episode order is being fetched or set, draws itself again. Its detail names
 * the run as `jobId`, so a page that waits for one run leaves the end of every other alone.
 */
const RUN_ENDED_EVENT = "task-run-ended";

/**
 * Says whether the event is the end of a run, rather than its progress or a file's end inside it.
 *
 * @param {*} parsed the decoded task.progress payload
 * @returns {boolean}
 */
function runEnded(parsed) {
    return TERMINAL_STATUSES.has(String(parsed?.status || "").toLowerCase()) && String(parsed?.media_file_id || "") === "";
}

/**
 * Says whether this event can have changed the number of active tasks.
 *
 * Progress ticks and transitions between working states keep the same membership. They do
 * not spend a database query. A move into or out of the queue may change it, because the count
 * leaves out a queued run that waits for its start time, which only the server can tell, and so
 * may every queued event of a run already in the queue, because it moves that run's start, such as
 * a series read that falls due sooner. The bounded map stops an open tab retaining every task id.
 *
 * @param {*} parsed the decoded task.progress payload
 * @returns {boolean}
 */
function activeTaskCountMayHaveChanged(parsed) {
    const jobKey = String(parsed?.task_job_id || "");
    const status = String(parsed?.status || "").toLowerCase();
    if (status === "") {
        return false;
    }

    const state = status === "queued" ? "queued" : (ACTIVE_TASK_STATUSES.has(status) ? "working" : "ended");
    if (jobKey === "") {
        return true;
    }

    const previous = lastTaskActiveState.get(jobKey);
    lastTaskActiveState.delete(jobKey);
    lastTaskActiveState.set(jobKey, state);
    while (lastTaskActiveState.size > ACTIVE_STATE_CACHE_LIMIT) {
        const oldest = lastTaskActiveState.keys().next().value;
        if (oldest === undefined) {
            break;
        }
        lastTaskActiveState.delete(oldest);
    }

    return previous === undefined || previous !== state || state === "queued";
}

/**
 * The Mercure live-update hook.
 *
 * It forwards every task event onto the window for the rest of the app, and applies the row,
 * scan-button, memory and library-stats events directly. The event names and the topics come
 * from `window.mediaUiBootstrap.mercure`, which the server injects from MercureEvents, so
 * there is one source for them.
 *
 * The connection itself belongs to app/mercure-worker, which holds one EventSource for the
 * whole browser and reopens it with a capped exponential backoff, and app/mercure-stream
 * attaches this page to it. This module registers the page's listeners on that stream and
 * names the page's topics through `appState.mercureUrl`.
 */

let titleTagsRefreshWired = false;
/** Undoes the previous run's stream registrations. See the note in initMercureHook(). */
/** @type {Array<() => void>} */
let pageListenerOffs = [];

/** @param {*} payload */
function refreshTitleTagUi(payload) {
    const titleIds = Array.isArray(payload?.media_title_ids)
        ? payload.media_title_ids.map(Number).filter((id) => Number.isInteger(id) && id > 0)
        : [];
    const catalogChanged = payload?.catalog_changed === true;

    if (document.getElementById("media-table-wrapper")) {
        appState._nextTableFetchReason = "titleTagsChanged";
        fetchTable({nocache: true});
    }

    if (!window.htmx) {
        return;
    }
    document.querySelectorAll('[id^="title-tags-"]').forEach((strip) => {
        const titleId = Number(strip.id.replace("title-tags-", ""));
        if (!catalogChanged && !titleIds.includes(titleId)) {
            return;
        }
        const fileView = strip instanceof HTMLElement && strip.dataset.fileView === "1"
            ? "?file_view=1"
            : "";
        window.htmx.ajax("GET", `/partials/title/${titleId}/tags${fileView}`, {
            target: `#title-tags-${titleId}`, swap: "outerHTML",
        });
    });
}

function initMercureHook() {
    // The event types come from the bootstrap the server injects, which is the one source.
    // layout.php emits window.mediaUiBootstrap.mercure.events from MercureEvents.
    const B = (window.mediaUiBootstrap?.mercure) || {events: {}, topics: {}};
    const EV = B.events || {};
    resetStagedChange();

    if (!titleTagsRefreshWired) {
        document.body.addEventListener("titleTagsChanged", (event) => {
            refreshTitleTagUi(/** @type {*} */ (event).detail || {});
        });
        titleTagsRefreshWired = true;
    }

    if (appState.debugDisableMercure) {
        log.debug("Mercure disabled by debug flag (debug_no_mercure=1).", null);
        liveUpdateLog("mercure.disabled.debug-flag", {
            queryParam: "debug_no_mercure", localStorageKey: "media_ui_debug_no_mercure",
        }, "warn");
        return;
    }

    if (!appState.mercureUrl) {
        log.debug("Mercure URL is empty. EventSource hook not started.", null);
        return;
    }

    // Every listener below is registered on the browser-wide stream in
    // app/mercure-stream, which owns the one EventSource this browser opens. Registering
    // rather than constructing is what keeps a tab from spending a socket of the six an
    // HTTP/1.1 origin allows.
    //
    // Registering again replaces the previous set rather than adding to it. The stream
    // holds its handlers in a Set per event name, and every handler below is a closure
    // built by this call, which the Set has no way to recognize as the one the previous
    // call added. A second run would leave both registered and the page would act on every
    // live update twice.
    pageListenerOffs.forEach((off) => off());
    pageListenerOffs = [];
    /**
     * @param {string} name
     * @param {(frame: {type: string, data: *, lastEventId: string}) => void} handler
     */
    const listen = (name, handler) => {
        pageListenerOffs.push(onMercureEvent(name, handler));
    };

    /** @param {MessageEvent|Event} event */
    const forwardTaskEvent = (event) => {
        appState._diag.mercureMessageCount++;
        const rawData = /** @type {MessageEvent} */ (event).data !== undefined ? /** @type {MessageEvent} */ (event).data : "";
        appState._diag.sidebarLastPayload = typeof rawData === "string" ? rawData.slice(0, 500) : rawData;
        window.dispatchEvent(new CustomEvent("task-progress-event", {detail: /** @type {MessageEvent} */ (event).data}));

        let parsed = null;
        if (typeof rawData === "string") {
            try {
                parsed = JSON.parse(rawData);
            } catch {
                parsed = null;
            }
        }

        liveUpdateLog("mercure.task-event", {
            eventType: event?.type || "message", taskKey: parsed?.task_key || null, status: parsed?.status || null, mediaFileId: parsed?.media_file_id || null, taskJobId: parsed?.task_job_id || null,
        });
    };

    // Both an unnamed SSE message and a named Mercure event are handled.
    listen("message", forwardTaskEvent);
    listen(EV.TASK_PROGRESS, forwardTaskEvent);

    // The scan button's state. When a scan-family job changes status, a DOM event is
    // dispatched and the scan-libraries button wrapper refetches itself, so nothing polls.
    listen(EV.TASK_PROGRESS, (event) => {
        try {
            const rawData = /** @type {MessageEvent} */ (event).data;
            if (typeof rawData === "string") {
                const parsed = JSON.parse(rawData);
                if (activeTaskCountMayHaveChanged(parsed)) {
                    document.body.dispatchEvent(new CustomEvent("active-task-count-changed", {bubbles: true}));
                    // An Accept run that ends, even one that failed, frees its rows on the
                    // Staged Files page, which renders them as being accepted until then.
                    if (parsed?.task_key && parsed.task_key === taskKey("acceptStaged")) {
                        document.body.dispatchEvent(new CustomEvent("staged-outputs-changed", {bubbles: true}));
                    }
                }
                if (runEnded(parsed)) {
                    document.body.dispatchEvent(new CustomEvent(RUN_ENDED_EVENT, {bubbles: true, detail: {jobId: Number(parsed?.task_job_id) || 0}}));
                }
                if (runEndedWithFailures(parsed)) {
                    document.body.dispatchEvent(new CustomEvent("health-may-have-changed", {bubbles: true}));
                }
                if (isScanTaskKey(parsed?.task_key) && isScanStatusTransition(parsed)) {
                    document.body.dispatchEvent(new CustomEvent("scan-state-changed", {bubbles: true, detail: scanStateDetail(parsed)}));
                }
            }
        } catch { /* ignore malformed */
        }
    });

    // Per-file status updates, which the task engine dispatches as one file's status
    // changes, so the task monitor swaps one row at a time.
    listen(EV.TASK_FILE_UPDATED, /** @param {MessageEvent|Event} event */(event) => {
        try {
            window.dispatchEvent(new CustomEvent("task-file-updated-event", {detail: /** @type {MessageEvent} */ (event).data}));
        } catch { /* ignore malformed */
        }
    });

    // The memory summary events on the /mem topic. The server publishes mem.summary
    // whenever worker memory moves by 1 MB or more, and the memWidget listener updates
    // #mem-summary without polling while the panel is closed.
    listen(EV.MEM_SUMMARY, /** @param {MessageEvent|Event} event */(event) => {
        try {
            const payload = event && typeof /** @type {MessageEvent} */ (event).data === "string" ? JSON.parse(/** @type {MessageEvent} */ (event).data) : null;
            if (payload?.current_mb) {
                window.dispatchEvent(new CustomEvent("mem-summary-event", {detail: payload}));
            }
        } catch { /* ignore malformed */
        }
    });

    // The live row updates, which are the scanner's row mutations and the batched status.
    // file.scanning spins the status icon on a row, row.mutation replaces, inserts or
    // removes one through app/row-mutation, and file.status carries a batched status for
    // many ids.
    /** @param {MessageEvent|Event} event */
    const parseSseData = (event) => {
        try {
            return event && typeof /** @type {MessageEvent} */ (event).data === "string" ? JSON.parse(/** @type {MessageEvent} */ (event).data) : null;
        } catch {
            return null;
        }
    };

    /**
     * @param {number|string} mediaFileId
     * @param {string} jobId the run the status belongs to
     * @param {string} status
     * @param {{reason?: string}} [options]
     */
    const setRowStatus = (mediaFileId, jobId, status, options = {}) => {
        const row = laneRowForFile(mediaFileId);
        if (row && applyRowStatus(row, jobId, status, options)) {
            trackRowScopedJobId(jobId, "setRowStatus", Number(mediaFileId) || null);
        }
    };

    // Job-list mutations, from a bulk status override, a bulk delete or a review. They are
    // not progress for one job: the list itself changed, and a tab that did not perform the
    // action has no other way to learn of it. The acting tab refreshes itself, and this
    // keeps every other open dashboard from showing rows that are terminal or gone. The
    // event counts the runs rather than naming them, so every tab refetches.
    listen(EV.TASK_JOBS_MUTATED, (event) => {
        const data = parseSseData(event);
        if (!data) {
            return;
        }
        liveUpdateLog("mercure.task.jobs.mutated", {
            action: String(data.action || ""),
            jobCount: Number(data.job_count || 0),
            status: data.status || null,
        });
        document.body.dispatchEvent(new CustomEvent("active-task-count-changed", {bubbles: true}));
        // A review or a status change can take a run out of the health warning's count.
        document.body.dispatchEvent(new CustomEvent("health-may-have-changed", {bubbles: true}));
        refreshTaskDashboardRegions(`mercure-jobs-${String(data.action || "mutated")}`);
    });

    // The background runner's word on each running run's worker, which the Task Dashboard's
    // card turns into its note that the run still works or may be stuck. It changes no row.
    listen(EV.TASK_WORKER, (event) => {
        const data = parseSseData(event);
        if (data && document.getElementById("task-activity-content")) {
            updateTaskWorkerPulse(data);
        }
    });

    listen(EV.FILE_SCANNING, (event) => {
        const data = parseSseData(event);
        liveUpdateLog("mercure.file.scanning", data || {parseError: true}, data ? "log" : "warn");
        if (data?.media_file_id) {
            setRowStatus(data.media_file_id, String(data.task_job_id || ""), "scanning");
        }
    });

    // The row mutation events, which carry replace, insert, remove and add_remove in one
    // shape. PHP's RowMutationPublisher emits one event with an `action` field, and
    // row-mutation.js dispatches it to the right DOM handler.
    listen(EV.ROW_MUTATION, (event) => {
        const data = parseSseData(event);
        if (!data || !data.action) {
            return;
        }
        handleRowMutation(data);
    });

    listen(EV.FILE_STATUS, (event) => {
        const data = parseSseData(event);
        liveUpdateLog("mercure.file.status", data || {parseError: true}, data ? "log" : "warn");
        if (!data || !Array.isArray(data.file_ids)) {
            return;
        }
        const status = String(data.lane || "");
        // A scan names its run apart from a task's, so the task monitor filters it out.
        const jobId = String(data.task_job_id || data.scan_job_id || "");
        data.file_ids.forEach((/** @type {number|string} */ id) => {
            setRowStatus(id, jobId, status, {reason: String(data.reasons?.[id] ?? data.reason ?? "")});
        });
        refreshActiveTaskResultRows(data.task_job_id, data.file_ids);
        if (data.task_job_id) {
            trackFolderTaskJob(String(data.task_job_id));
        }
    });

    // The library stats are ready, so the library stats panel reloads. While the panel is
    // stale, the event fires at the element that declares hx-trigger="libraryStatsReady",
    // which is the spinner inside library-stats-panel.php. That spinner refetches the panel
    // into #library-stats-panel-loader and so replaces itself, and an event fired at the
    // loader would not reach it, because a DOM event bubbles up rather than down. A panel
    // rendered from fresh statistics has no spinner, so the loader, which takes the same
    // event, reads it again: statistics computed while a first scan still walked are fresh
    // and hold a part of the library, and the scan computes them again at its end. A loader
    // that holds no panel yet, which is the one section element it ever holds, has nothing
    // to read again.
    listen(EV.LIBRARY_STATS_READY, () => {
        if (!window.htmx) {
            return;
        }
        const spinner = document.getElementById("library-stats-watcher");
        if (spinner) {
            window.htmx.trigger(spinner, "libraryStatsReady");
            return;
        }
        const loader = document.getElementById("library-stats-panel-loader");
        if (loader?.querySelector("section")) {
            window.htmx.trigger(loader, "libraryStatsReady");
        }
    });

    // The number of files waiting in Staged Files. The top bar badge and the page refetch
    // themselves on the DOM event, which passOnStagedChange() raises at most once a second.
    listen(EV.STAGED_OUTPUTS_CHANGED, (event) => {
        const data = parseSseData(event);
        if (data) {
            passOnStagedChange(data);
        }
    });

    // The number of subtitles waiting on New Subtitles. The top bar link and the page refetch
    // themselves on the DOM event.
    listen(EV.NEW_SUBTITLES_CHANGED, (event) => {
        const data = parseSseData(event);
        if (data) {
            document.body.dispatchEvent(new CustomEvent("new-subtitles-changed", {bubbles: true, detail: data}));
        }
    });

    // The background stored a subtitle manager's history for rows of New Subtitles. The page draws
    // those of them it shows again on the DOM event.
    listen(EV.SUBTITLE_DOWNLOADS_READ, (event) => {
        const data = parseSseData(event);
        if (data) {
            document.body.dispatchEvent(new CustomEvent("subtitle-downloads-read", {bubbles: true, detail: data}));
        }
    });

    // Read New Subtitles read rows of New Subtitles and kept their alerts. The page draws those of
    // them it shows again on the DOM event.
    listen(EV.NEW_SUBTITLES_READ, (event) => {
        const data = parseSseData(event);
        if (data) {
            document.body.dispatchEvent(new CustomEvent("new-subtitles-read", {bubbles: true, detail: data}));
        }
    });

    // A feature switch changed which pages the top bar shows. The bar fetches its pages again on
    // the DOM event, which the tab that saved the switch also raises from the save's answer.
    listen(EV.TOPBAR_PAGES_CHANGED, (event) => {
        if (parseSseData(event)) {
            document.body.dispatchEvent(new CustomEvent("topbar-pages-changed", {bubbles: true}));
        }
    });

    // A connection was added, removed, turned on or off, or changed, in this tab or another. A
    // page that says what a piece of work needs, such as the schedules lists, reads it again on
    // the DOM event, so a schedule that waited for a media manager shows its next run.
    listen(EV.CONNECTIONS_CHANGED, (event) => {
        if (parseSseData(event)) {
            document.body.dispatchEvent(new CustomEvent("connections-changed", {bubbles: true}));
        }
    });

    // A check of the connection monitor changed what Settings → Status shows: a connection is
    // unavailable or answers again, or a failed run is no longer counted because of one. The page
    // and the top bar's count read it again on the DOM event.
    listen(EV.HEALTH_CHANGED, (event) => {
        if (parseSseData(event)) {
            document.body.dispatchEvent(new CustomEvent("health-changed", {bubbles: true}));
        }
    });

    // A decision on Metadata Matches, made in this tab or another, changed what it counts. The top
    // bar link, the overview, and a view's counts refetch themselves on the DOM event, which the
    // tab that decided also raises from the decision's answer, and a view takes away the card of
    // each title the decision took off, which only this event names. A run of Set Episode Order in
    // Plex asks with `redraw` that a view showing one of the series it set be drawn again instead, and
    // with `applying` that even the tab that started the run draw it, while the server applies the order.
    // With `server_reads` only the cards that say Updating after a rename are drawn, and `run_id` names
    // a run that was started on a series, which a card that shows it already does not draw again for.
    listen(EV.PROVIDER_MATCHES_CHANGED, (event) => {
        const data = parseSseData(event);
        if (data) {
            const titleIds = Array.isArray(data.title_ids) ? data.title_ids.filter((id) => Number.isInteger(id)) : [];
            document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds, redraw: data.redraw === true, applying: data.applying === true, serverReads: data.server_reads === true, runId: Number(data.run_id) || 0}}));
        }
    });

    // Bazarr downloaded a subtitle that waits on New Subtitles. app/subtitle-arrival-toast raises
    // the toast with its Review button.
    listen(EV.SUBTITLE_ARRIVED, (event) => {
        const data = parseSseData(event);
        if (data) {
            document.body.dispatchEvent(new CustomEvent("subtitle-arrived", {bubbles: true, detail: data}));
        }
    });

    // A request to the subtitle manager did not end as asked. app/subtitle-request-toast raises
    // the toast that says why.
    listen(EV.SUBTITLE_REQUEST_FAILED, (event) => {
        const data = parseSseData(event);
        if (data) {
            document.body.dispatchEvent(new CustomEvent("subtitle-request-failed", {bubbles: true, detail: data}));
        }
    });

    // The run that sent requests to the subtitle manager ended. app/new-subtitles writes what
    // happened into the line New Subtitles showed when they were asked.
    listen(EV.SUBTITLE_REQUESTS_ENDED, (event) => {
        const data = parseSseData(event);
        if (data) {
            document.body.dispatchEvent(new CustomEvent("subtitle-requests-ended", {bubbles: true, detail: data}));
        }
    });

    listen(EV.TITLE_TAGS_CHANGED, (event) => {
        const data = parseSseData(event);
        if (data) {
            document.body.dispatchEvent(new CustomEvent("titleTagsChanged", {detail: data}));
        }
    });

    // A script task's row moved, so Settings → Script Tasks reads its list again.
    listen(EV.SCRIPT_TASKS_UPDATED, () => {
        document.body.dispatchEvent(new CustomEvent("script-tasks-updated", {bubbles: true}));
    });

    // An app's webhook job ended, so Setup's Automation step and Settings → Status draw its result.
    listen(EV.SETUP_WEBHOOKS_UPDATED, () => {
        document.body.dispatchEvent(new CustomEvent("setup-webhooks-updated", {bubbles: true}));
    });

    // The event-history flush, which the Events settings page shows.
    listen(EV.EVENTS_FLUSHED, (event) => {
        const data = parseSseData(event);
        if (!data) {
            return;
        }
        liveUpdateLog("mercure.events.flushed", {
            rows: Array.isArray(data.rows) ? data.rows.length : 0,
        });
        window.dispatchEvent(new CustomEvent("events-flushed-event", {detail: data}));
    });

    // The end of one notification attempt, which Settings → Notifications shows.
    listen(EV.NOTIFICATION_DELIVERED, (event) => {
        const data = parseSseData(event);
        if (data) {
            window.dispatchEvent(new CustomEvent("notification-delivered-event", {detail: data}));
        }
    });

    // Each time this tab turns live, the first time included, every region and module that a
    // live update refreshes reads its state again, because the hub replays nothing published
    // before this tab's topics reached it or while the connection was down. A region names
    // `live-updates-opened from:body` in its hx-trigger, and tests/js/live-updates-reread-guard
    // holds that each one does.
    pageListenerOffs.push(onMercureOpen(() => {
        document.body.dispatchEvent(new CustomEvent("live-updates-opened", {bubbles: true}));
    }));

    startMercureStream(appState.mercureUrl);
}

/** The least time between two `staged-outputs-changed` events a message of the server raises, in ms. */
const STAGED_CHANGE_INTERVAL_MS = 1000;

/** How long after the person's last wheel turn, scroll, or key a message about Staged Files waits, in ms. */
const STAGED_CHANGE_HOLD_MS = 500;

/** When the person last turned the wheel, scrolled, or pressed a key, by `Date.now()`. */
let lastInteractionAt = -Infinity;

/**
 * What the last message about Staged Files said that no event has passed on yet, the rows every
 * message since the last event named, whether one of them named none or the tab was hidden, the
 * time the last event was raised, and the timer that raises the next one.
 *
 * @type {{detail: Record<string, unknown>|null, ids: Set<number>, whole: boolean, at: number, timer: number|null}}
 */
const stagedChange = {detail: null, ids: new Set(), whole: false, at: -Infinity, timer: null};

/**
 * Raises `staged-outputs-changed` for a message that the number of files waiting in Staged Files
 * changed, at most once a second. A run that stages several files a second sends a message for
 * each, and the Staged Files page and the top bar read their lists on each event, so the first
 * message is passed on at once, the next ones wait for the second to be over, and the last one is
 * passed on when the messages stop, so the page shows each count within a second and never keeps
 * a list as it was while a long fast run goes on. While the person scrolls or types, a message
 * waits until half a second after their last wheel turn, scroll, or key, because a read that lands
 * between two of them holds up the next by 30 to 50 milliseconds, even when it draws only the rows
 * that changed. A hidden tab,
 * which nobody sees, passes nothing on until it is shown, and then passes on the last message at once.
 *
 * The event names in `ids` every row the messages it passes on named, so the page reads only those
 * rows. It names none when one of the messages named none, or when the tab was hidden, so the page
 * reads its whole list then.
 *
 * @param {Record<string, unknown>} detail the message, with the number of files waiting and the rows it named
 */
function passOnStagedChange(detail) {
    stagedChange.detail = detail;
    if (Array.isArray(detail.ids)) {
        detail.ids.forEach((id) => stagedChange.ids.add(Number(id)));
    } else {
        stagedChange.whole = true;
    }
    if (document.hidden) {
        stagedChange.whole = true;
    }
    if (stagedChange.timer !== null || document.hidden) {
        return;
    }
    scheduleStagedChange();
}

/** Raises the event for the message that waits once its second is over and the person rests, else sets the timer for then. */
function scheduleStagedChange() {
    const wait = Math.max(stagedChange.at + STAGED_CHANGE_INTERVAL_MS, lastInteractionAt + STAGED_CHANGE_HOLD_MS) - Date.now();
    if (wait <= 0) {
        raiseStagedChange();
        return;
    }
    stagedChange.timer = window.setTimeout(() => {
        stagedChange.timer = null;
        if (stagedChange.detail !== null) {
            scheduleStagedChange();
        }
    }, wait);
}

/** Notes that the person turned the wheel, scrolled, or pressed a key. */
function noteInteraction() {
    lastInteractionAt = Date.now();
}

/** Raises the event for the message that waits, unless the tab is hidden, which shows it when it is shown. */
function raiseStagedChange() {
    const detail = stagedChange.detail;
    if (detail === null || document.hidden) {
        return;
    }
    const rest = {...detail};
    delete rest.ids;
    const ids = stagedChange.whole ? undefined : [...stagedChange.ids].sort((a, b) => a - b);
    stagedChange.detail = null;
    stagedChange.ids = new Set();
    stagedChange.whole = false;
    stagedChange.at = Date.now();
    document.body.dispatchEvent(new CustomEvent("staged-outputs-changed", {bubbles: true, detail: ids === undefined ? rest : {...rest, ids}}));
}

/** Forgets what waits, for a page whose listeners start again. */
function resetStagedChange() {
    if (stagedChange.timer !== null) {
        window.clearTimeout(stagedChange.timer);
    }
    stagedChange.detail = null;
    stagedChange.ids = new Set();
    stagedChange.whole = false;
    stagedChange.at = -Infinity;
    stagedChange.timer = null;
    lastInteractionAt = -Infinity;
}

// A scroll of the page or of a list in it reaches the document only in the capture phase.
for (const type of ["wheel", "scroll", "keydown"]) {
    document.addEventListener(type, noteInteraction, {capture: true, passive: true});
}

// A tab shown again passes on at once what it heard while it was hidden.
document.addEventListener("visibilitychange", () => {
    if (!document.hidden && stagedChange.timer === null) {
        raiseStagedChange();
    }
});

export {
    activeTaskCountMayHaveChanged,
    initMercureHook,
    isScanStatusTransition,
    RUN_ENDED_EVENT,
    runEnded,
    runEndedWithFailures,
};
