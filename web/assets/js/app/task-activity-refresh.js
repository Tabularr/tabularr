import {countText, elapsed, formatCount} from "app/count-formatter";
import {onMercureOpen} from "app/mercure-stream";
import {appState} from "app/state";
import {setValueTitle} from "app/value-title";

/**
 * The task dashboard's progress updates, applied directly, and the throttled HTMX refresher
 * for an active-card lifecycle change, and the waits that read a region again when a run that
 * waits for its start time starts, on every page.
 *
 * The dashboard's history controls and rows are never refresh targets.
 */

const ACTIVE_STATUSES = new Set(["queued", "starting", "running", "cancel_requested"]);
// A queued run has no worker yet and waits for its turn, so only these get the card's note.
const WORKER_STATUSES = new Set(["starting", "running", "cancel_requested"]);
const LIFECYCLE_STATUSES = [
    "queued",
    "starting",
    "running",
    "cancel_requested",
    "completed",
    "completed_with_errors",
    "failed",
    "canceled",
];
const STATUS_LABELS = {
    queued: "Queued",
    starting: "Starting",
    running: "Running",
    cancel_requested: "Cancel requested",
    completed: "Completed",
    completed_with_errors: "Completed with errors",
    failed: "Failed",
    canceled: "Canceled",
};

/**
 * How long an active card's line may stay unchanged before its note says how long ago it changed.
 *
 * The note is the browser's own check, and it is independent of anything the server does, so
 * it covers a silence nobody has thought of, including a dead EventSource or a stopped hub.
 * What the note says comes from the background runner's pulse, which tells a worker that is
 * still working from one that may be stuck.
 *
 * It is two minutes, because a healthy run publishes at up to 1 Hz on this topic and most
 * quiet stretches of a working run are far below that.
 */
const STALE_AFTER_MS = 120000;

/**
 * How long a pulse from the background runner counts, which is four of its pulses, one every
 * RUN_WORKER_PULSE_SECONDS in SettingsRegistry. A pulse older than this says nothing, because
 * the runner or the hub may have stopped since.
 */
const PULSE_FRESH_MS = 60000;

/** How often the staleness sweep runs. It costs a few DOM reads per active card. */
const STALE_CHECK_INTERVAL_MS = 15000;

/** How often a running card's elapsed time counts on, which is the step its text shows. */
const ELAPSED_TICK_MS = 1000;

/**
 * How far this browser's clock may fall behind the time that passed between two readings before
 * it counts as set back. Two readings are a second apart and never differ by this much.
 */
const CLOCK_SET_BACK_TOLERANCE_MS = 2000;

/** The clock and the time since the page loaded at the last reading, and how far the clock was set back since. */
const steadyClock = {wall: Number.NaN, ticks: Number.NaN, setBackMs: 0};

/**
 * This browser's clock for the elapsed times, which never goes back.
 *
 * A run's elapsed time is the clock's time since the run started, so the time a PC slept
 * counts, because the clock went on while no timer ran. A clock that is set back during a run
 * would put the start in the future, so each reading compares how far the clock moved with how
 * much time the page counted since the reading before, and what the clock fell behind is added
 * from then on. A clock that jumps ahead reads like a PC that slept, because the time the page
 * counts stands still during sleep in some browsers, so that jump stays in the time shown
 * until the card is drawn again.
 *
 * @returns {number}
 */
function steadyNow() {
    const wall = Date.now();
    const ticks = window.performance.now();
    if (Number.isFinite(steadyClock.wall)) {
        const behind = (ticks - steadyClock.ticks) - (wall - steadyClock.wall);
        if (behind > CLOCK_SET_BACK_TOLERANCE_MS) {
            steadyClock.setBackMs += behind;
        }
    }
    steadyClock.wall = wall;
    steadyClock.ticks = ticks;
    return wall + steadyClock.setBackMs;
}

/**
 * @param {*} value
 * @returns {string}
 */
function normalizeStatus(value) {
    return String(value || "").toLowerCase();
}

/**
 * @param {*} value
 * @returns {number}
 */
function normalizePercent(value) {
    const percent = Number(value);
    if (!Number.isFinite(percent)) {
        return 0;
    }
    return Math.max(0, Math.min(100, Math.round(percent)));
}

/**
 * Updates the lifecycle classes the active cards and the history rows share.
 *
 * @param {HTMLElement} element
 * @param {string} status
 * @param {boolean} includeCardState
 */
function updateStatusClasses(element, status, includeCardState = false) {
    LIFECYCLE_STATUSES.forEach((knownStatus) => {
        element.classList.remove(`td-is-${knownStatus}`);
        if (includeCardState) {
            element.classList.remove(`is-${knownStatus}`);
        }
    });
    element.classList.add(`td-is-${status}`);
    if (includeCardState) {
        element.classList.add(`is-${status}`);
    }
    element.dataset.taskStatus = status;
}

/**
 * Applies a task.progress payload to that job's dashboard elements directly.
 *
 * A progress tick never replaces the history region. Only an active-card lifecycle change
 * asks the server to add or remove the card.
 *
 * @param {*} payload
 * @param {string} reason
 */
export function updateTaskActivityProgress(payload, reason = "mercure-task-event") {
    if (!payload || typeof payload !== "object" || !document.getElementById("task-activity-content")) {
        return;
    }

    const jobId = Number.parseInt(String(payload.task_job_id || ""), 10);
    const status = normalizeStatus(payload.status);
    if (!Number.isInteger(jobId) || jobId < 1 || !LIFECYCLE_STATUSES.includes(status)) {
        return;
    }

    const percent = normalizePercent(payload.percent);
    const statusLabel = STATUS_LABELS[status] || status;
    const activeCard = document.getElementById(`td-active-job-${jobId}`);
    const historyRow = document.getElementById(`td-history-job-${jobId}`);

    // A run that waits for its start time has its card drawn hidden, and a run that goes back to
    // the queue, or whose start moved later, may wait for one now, which only the server can tell.
    // An event of either, such as its start or a change that brings it forward, reads Active Now
    // again, so its card shows when it is due and leaves while it waits.
    if (activeCard && (activeCard.hasAttribute("data-task-waits-for-start") || payload.start_moved === true
        || (status === "queued" && WORKER_STATUSES.has(normalizeStatus(activeCard.dataset.taskStatus))))) {
        triggerTaskActivityRefresh(false, `${reason}-start-time`);
    }

    if (activeCard) {
        const before = cardLine(activeCard);
        updateStatusClasses(activeCard, status, true);
        const percentLabel = activeCard.querySelector(".td-progress-pct");
        const progressBar = activeCard.querySelector(".td-run-progress .progress");
        const progressFill = /** @type {HTMLElement | null} */ (progressBar?.querySelector(".progress__fill") ?? null);
        const statusBadge = activeCard.querySelector(".td-run-status");
        const logLine = activeCard.querySelector(".td-detail-value.is-log");
        if (percentLabel) {
            percentLabel.textContent = `${percent}%`;
        }
        if (progressFill) {
            progressFill.style.width = `${percent}%`;
        }
        // A run that has not started sweeps rather than standing at 0%.
        progressBar?.classList.toggle("progress--busy", status === "queued" || status === "starting");
        if (statusBadge) {
            statusBadge.textContent = statusLabel;
        }
        if (logLine && typeof payload.message === "string" && payload.message !== "") {
            logLine.textContent = payload.message;
            setValueTitle(logLine, payload.message);
        }
        if (WORKER_STATUSES.has(status)) {
            showLiveTally(activeCard, payload.result_counts);
        }
        // The note says how long ago the line changed, so an event that changes nothing on the
        // card leaves it as it is. Whether the run still works comes from the worker's pulse.
        if (cardLine(activeCard) !== before) {
            markCardHeardFrom(activeCard, Date.now());
        }
        // A queued card that starts has no start the server drew, so it counts from now, and a
        // finished one keeps the time it reached until the region refresh removes it.
        if (WORKER_STATUSES.has(status)) {
            showElapsed(activeCard, steadyNow());
            startTaskElapsedTicker();
        }
    }

    // A row the server drew for a finished run holds that run's results, which only the server
    // can write. A run sends more than one event as it ends, so a later one must leave them be.
    const rowWasActive = historyRow !== null && ACTIVE_STATUSES.has(normalizeStatus(historyRow.dataset.taskStatus));
    if (historyRow && (rowWasActive || ACTIVE_STATUSES.has(status))) {
        updateStatusClasses(historyRow, status);
        const statusText = historyRow.querySelector(".td-row-status-text");
        const progressFill = /** @type {HTMLElement | null} */ (historyRow.querySelector("[data-task-progress-fill]"));
        const progressLabel = historyRow.querySelector("[data-task-progress-label]");
        if (statusText) {
            statusText.textContent = statusLabel;
        }
        if (progressFill) {
            progressFill.style.width = `${percent}%`;
        }
        if (progressLabel) {
            const label = ACTIVE_STATUSES.has(status) ? `${percent}% complete` : statusLabel;
            progressLabel.textContent = label;
            setValueTitle(progressLabel, label);
        }
    }

    // Turned off, Active Now draws no card, so a run without one asks for none.
    if (ACTIVE_STATUSES.has(status) && !activeCard) {
        if (document.getElementById("td-active-results")?.dataset.activeNow !== "off") {
            triggerTaskActivityRefresh(false, `${reason}-add-active-card`);
        }
        return;
    }

    if (!ACTIVE_STATUSES.has(status) && (activeCard || !historyRow || rowWasActive)) {
        // Both regions are refreshed, which is what a bulk action does. Leaving history alone
        // on a terminal event keeps a finished job out of the list until a page reload,
        // including one that finished under a status filter that excluded it while it ran,
        // and leaves a row drawn while the run worked without its results when Active Now
        // draws no card.
        refreshTaskDashboardRegions(`${reason}-terminal`);
    }
}

/**
 * Writes a running card's count under its results bar from the counts the push carries, as "2,550
 * of 3,181 checked" or "20 of 40 processed", in the word the server drew the card with, and draws
 * the bar's parts again. A card the server drew with no word keeps the results it was drawn with,
 * because only the server writes those.
 *
 * @param {HTMLElement} card
 * @param {*} counts the push's `result_counts`, as `{done: 4, whole: 10, evaluated: 3, failed: 1,
 *     skipped: 2, changed: 1, matched: 0, would_change: 0}`
 */
function showLiveTally(card, counts) {
    const tally = /** @type {HTMLElement | null} */ (card.querySelector(".td-tally-summary[data-live-tally]"));
    const line = tally?.querySelector(".td-summary-line");
    if (!tally || !line || !counts || typeof counts !== "object") {
        return;
    }
    const done = Number(counts.done);
    const whole = Number(counts.whole);
    if (!Number.isInteger(done) || !Number.isInteger(whole) || whole < 1 || done < 0) {
        return;
    }
    const text = `${formatCount(Math.min(done, whole))} of ${formatCount(whole)} ${tally.dataset.liveTally}`;
    line.textContent = text;
    setValueTitle(tally, text);
    showLiveBar(card, counts, whole);
}

/**
 * Draws a running card's results bar again from the push's counts, with the parts and the rule of
 * TaskDashboardRowPresenter::breakdown(): the matched or changed files first, as the bar's
 * `data-live-bar` names, then the files checked and left as they were, the failed files, and the
 * skipped files, each as a share of the whole. A card the server drew with no live bar keeps its bar.
 *
 * @param {HTMLElement} card
 * @param {Record<string, *>} counts
 * @param {number} whole
 */
function showLiveBar(card, counts, whole) {
    const bar = /** @type {HTMLElement | null} */ (card.querySelector(".progress[data-live-bar]"));
    if (!bar) {
        return;
    }
    const count = (/** @type {string} */ name) => {
        const value = Number(counts[name]);
        return Number.isInteger(value) && value > 0 ? value : 0;
    };
    const positiveCount = {matched: count("matched"), changed: count("changed") + count("would_change")}[bar.dataset.liveBar || ""] ?? 0;
    const positive = Math.min(whole, positiveCount);
    const failed = Math.min(whole - positive, count("failed"));
    const skipped = Math.min(whole - positive - failed, count("skipped"));
    const neutral = Math.min(whole - positive - failed - skipped, Math.max(0, count("evaluated") - positive - failed));
    const parts = {ok: positive, neutral, fail: failed, skip: skipped};
    for (const [part, n] of Object.entries(parts)) {
        const segment = /** @type {HTMLElement | null} */ (bar.querySelector(`.td-breakdown-${part}`));
        if (segment) {
            segment.style.width = `${Number(((n / whole) * 100).toFixed(2))}%`;
        }
    }
    bar.hidden = false;
}

/**
 * What a card shows a person as its line: the status, the percent, the count under its results
 * bar, and the log line.
 *
 * @param {HTMLElement} card
 * @returns {string}
 */
function cardLine(card) {
    return [
        card.dataset.taskStatus || "",
        card.querySelector(".td-progress-pct")?.textContent || "",
        card.querySelector(".td-tally-summary[data-live-tally]")?.textContent || "",
        card.querySelector(".td-detail-value.is-log")?.textContent || "",
    ].join("\n");
}

/**
 * A length of time in words, such as "45 seconds", "4 minutes", or "1 hour and 5 minutes".
 *
 * @param {number} ms
 * @returns {string}
 */
function durationWords(ms) {
    const seconds = Math.max(0, Math.round(ms / 1000));
    if (seconds < 60) {
        return countText(seconds, "second", "seconds");
    }
    if (seconds < 3600) {
        return countText(Math.floor(seconds / 60), "minute", "minutes");
    }
    const hours = countText(Math.floor(seconds / 3600), "hour", "hours");
    const minutes = Math.floor((seconds % 3600) / 60);
    return minutes === 0 ? hours : `${hours} and ${countText(minutes, "minute", "minutes")}`;
}

/**
 * A run's elapsed time as the server writes it on the card, such as "45s elapsed", "3m 9s
 * elapsed", or "1h 05m elapsed".
 *
 * @param {number} ms
 * @returns {string}
 */
export function elapsedLabel(ms) {
    return `${elapsed(ms / 1000)} elapsed`;
}

/**
 * Writes a started run's elapsed time on its card, counted in this browser from the seconds the
 * server rendered, so no request is needed and the clocks of the two machines never meet.
 *
 * The first call notes the moment the run started by this browser's clock, as {@link steadyNow}
 * reads it, so a clock that is set back does not stop the count. A card that turned running
 * after it was drawn has no seconds from the server and counts from that call. A queued or
 * finished card is left as it is, so its time stops where the run ended.
 *
 * @param {HTMLElement} card
 * @param {number} now
 */
function showElapsed(card, now) {
    if (!WORKER_STATUSES.has(normalizeStatus(card.dataset.taskStatus))) {
        return;
    }
    let startedAt = Number.parseInt(String(card.dataset.taskStartedLocalAt || ""), 10);
    if (!Number.isFinite(startedAt)) {
        const rendered = Number.parseInt(String(card.dataset.taskElapsedSeconds || ""), 10);
        startedAt = now - (Number.isFinite(rendered) ? Math.max(0, rendered) * 1000 : 0);
        card.dataset.taskStartedLocalAt = String(startedAt);
    }
    const label = card.querySelector(".td-progress-elapsed");
    if (label) {
        label.textContent = elapsedLabel(now - startedAt);
    }
}

/**
 * Counts on every started run's elapsed time.
 *
 * @param {number} now a reading of {@link steadyNow}
 */
export function tickElapsedTimes(now = steadyNow()) {
    document.querySelectorAll("[data-task-active-card]").forEach((element) => {
        showElapsed(/** @type {HTMLElement} */ (element), now);
    });
}

/**
 * Counts the elapsed times on every second while the dashboard is on screen. It is idempotent,
 * like the staleness sweep it starts and stops with.
 */
function startTaskElapsedTicker() {
    if (appState._taskElapsedTimer !== null || !document.getElementById("task-activity-content")) {
        return;
    }
    appState._taskElapsedTimer = window.setInterval(() => {
        if (!document.getElementById("task-activity-content")) {
            stopTaskStalenessWatch();
            return;
        }
        tickElapsedTimes();
    }, ELAPSED_TICK_MS);
}

/**
 * Stamp a card's line as having just changed.
 *
 * @param {HTMLElement} card
 * @param {number} at
 */
function markCardHeardFrom(card, at) {
    card.dataset.taskLastEventAt = String(at);
    showCardNote(card, cardNote(card, at));
}

/**
 * Puts a sentence in the card's note, or hides the note for an empty one.
 *
 * @param {HTMLElement} card
 * @param {string} sentence
 */
function showCardNote(card, sentence) {
    const marker = /** @type {HTMLElement | null} */ (card.querySelector("[data-task-stale-marker]"));
    if (!marker) {
        return;
    }
    const text = marker.querySelector("[data-task-stale-text]") || marker;
    text.textContent = sentence;
    marker.hidden = sentence === "";
}

/**
 * Takes the background runner's word on a running run's worker, a task.worker event, and
 * says it on the run's card at once.
 *
 * @param {*} payload
 * @param {number} now
 */
export function updateTaskWorkerPulse(payload, now = Date.now()) {
    if (!payload || typeof payload !== "object") {
        return;
    }
    const jobId = Number.parseInt(String(payload.task_job_id || ""), 10);
    const worker = String(payload.worker || "");
    if (!Number.isInteger(jobId) || jobId < 1 || !["working", "silent", "stopped", "gone"].includes(worker)) {
        return;
    }
    const card = document.getElementById(`td-active-job-${jobId}`);
    if (!card) {
        return;
    }
    card.dataset.taskWorker = worker;
    card.dataset.taskWorkerQuietSeconds = String(Math.max(0, Number(payload.quiet_seconds) || 0));
    card.dataset.taskWorkerHeardAt = String(now);
    markStaleTaskCards(now);
}

/**
 * The note for an active card, or "" for none.
 *
 * A worker the pulse calls gone, stopped, or silent makes the card say at once that the run may be
 * stuck and what a person can do. A working one, or none heard lately, says nothing until the
 * line has stood still for {@link STALE_AFTER_MS}, and then says how long ago it changed, with
 * the pulse's word that the run still works when there is one.
 *
 * @param {HTMLElement} card
 * @param {number} now
 * @returns {string}
 */
function cardNote(card, now) {
    if (!WORKER_STATUSES.has(normalizeStatus(card.dataset.taskStatus))) {
        return "";
    }
    const heardAt = Number.parseInt(String(card.dataset.taskWorkerHeardAt || ""), 10);
    const heard = String(card.dataset.taskWorker || "");
    // A gone process never comes back, and the duty stops pulsing a run once it is reaped, so
    // only the other words go stale.
    const pulse = heard === "gone" || (Number.isFinite(heardAt) && now - heardAt < PULSE_FRESH_MS) ? heard : "";
    if (pulse === "gone") {
        return "This run may be stuck, because its worker process is no longer running. You can end it with the Cancel button on this card.";
    }
    if (pulse === "stopped") {
        return "This run may be stuck, because its worker process is stopped and runs no code. You can end it with the Cancel button on this card.";
    }
    if (pulse === "silent") {
        const quietMs = (Number(card.dataset.taskWorkerQuietSeconds) || 0) * 1000 + (now - heardAt);
        return `This run may be stuck, because its worker has written nothing for ${durationWords(quietMs)}. You can end it with the Cancel button on this card.`;
    }

    const lastEventAt = Number.parseInt(String(card.dataset.taskLastEventAt || ""), 10);
    if (!Number.isFinite(lastEventAt) || lastEventAt <= 0 || now - lastEventAt < STALE_AFTER_MS) {
        return "";
    }
    const since = durationWords(now - lastEventAt);
    return pulse === "working"
        ? `This run is still working, although its line last changed ${since} ago.`
        : `Its line last changed ${since} ago.`;
}

/**
 * Says on each card of a started run whether it is still working once its line has stood still.
 *
 * The note has its own row and touches neither the log line's text nor its title. The message
 * is the server's last word and stays that. The note is the browser saying how long ago that
 * word was and what the worker's pulse says, which is a different claim and is not mistaken
 * for one the server made. A finished card is finished rather than stale, so it has no note.
 *
 * @param {number} now
 */
export function markStaleTaskCards(now = Date.now()) {
    document.querySelectorAll("[data-task-active-card]").forEach((element) => {
        const card = /** @type {HTMLElement} */ (element);
        showCardNote(card, cardNote(card, now));
    });
}

/**
 * Runs the staleness sweep while the dashboard is on screen, and counts the elapsed times on
 * every second.
 *
 * It is idempotent, because the bootstrap and every HTMX swap of the active region may call
 * it.
 */
export function startTaskStalenessWatch() {
    if (appState._taskStalenessTimer !== null || !document.getElementById("task-activity-content")) {
        return;
    }

    appState._taskStalenessTimer = window.setInterval(() => {
        // The dashboard can be navigated away from without a word, and an interval that
        // outlives its page is a leak that also throws on every tick.
        if (!document.getElementById("task-activity-content")) {
            stopTaskStalenessWatch();
            return;
        }
        markStaleTaskCards();
    }, STALE_CHECK_INTERVAL_MS);

    markStaleTaskCards();
    tickElapsedTimes();
    startTaskElapsedTicker();
}

export function stopTaskStalenessWatch() {
    if (appState._taskStalenessTimer !== null) {
        window.clearInterval(appState._taskStalenessTimer);
        appState._taskStalenessTimer = null;
    }
    if (appState._taskElapsedTimer !== null) {
        window.clearInterval(appState._taskElapsedTimer);
        appState._taskElapsedTimer = null;
    }
}

/**
 * Reads Active Now again when its next card shows or leaves, which the region drawn last says in
 * `data-task-next-change-ms`.
 *
 * A run's card shows only once the run has existed a few seconds, a run that waits for its start
 * time shows its card when that time comes, and a finished run keeps its card a few seconds more,
 * which the server's ActiveNowCards decides. Nothing else may happen
 * on the page meanwhile, so this wait is what shows or removes that card. One wait is kept, the one
 * the region drawn last asks for, because every read of the region draws every card anew.
 *
 * Every swap on the page calls this, also a swap of the history, so a wait the region still asks for
 * with the same value is kept rather than set again from the start. Set again, the wait for a start
 * time hours away would move later with every swap and the card would not show when it is due.
 */
export function scheduleActiveNowChange() {
    const asked = String(document.getElementById("td-active-results")?.dataset.taskNextChangeMs || "");
    if (appState._activeNowChangeTimer !== null && asked === appState._activeNowChangeFor) {
        return;
    }
    if (appState._activeNowChangeTimer !== null) {
        window.clearTimeout(appState._activeNowChangeTimer);
        appState._activeNowChangeTimer = null;
    }
    appState._activeNowChangeFor = asked;
    const wait = Number.parseInt(asked, 10);
    if (!Number.isFinite(wait) || wait <= 0) {
        return;
    }
    appState._activeNowChangeTimer = window.setTimeout(() => {
        appState._activeNowChangeTimer = null;
        triggerTaskActivityRefresh(true, "active-now-change");
    }, wait);
}

/**
 * Starts the sweep and starts it again after every HTMX swap.
 *
 * A lifecycle change refreshes the active region, which adds a card with its
 * server-rendered stamps. Running the sweep again on settle marks a card that arrives
 * already stale at once rather than up to one interval later.
 */
export function installTaskStalenessWatch() {
    document.addEventListener("htmx:afterSettle", () => {
        if (document.getElementById("task-activity-content")) {
            startTaskStalenessWatch();
            markStaleTaskCards();
            tickElapsedTimes();
        } else {
            stopTaskStalenessWatch();
        }
        scheduleActiveNowChange();
    });
    startTaskStalenessWatch();
    scheduleActiveNowChange();
}

/**
 * Reads Active Now and the history again each time the page's live updates connect, the first
 * time and after every reconnect.
 *
 * A stream that opens replays nothing, so a run that ended before the page was listening, or
 * while its connection was down, sent its last event to nobody, and its card said Running until
 * the page was loaded again. A scan of a few hundred files ends within seconds, which is less
 * than a slow connection takes to open. A run that started meanwhile has its card added by the
 * same read. A read asked for while the dashboard's first answer is still on its way waits for
 * that answer to settle, and so does a run's end that arrives then.
 *
 * @param {(handler: () => void) => (() => void)} onOpen the stream's open event, for a test
 */
export function installTaskDashboardResync(onOpen = onMercureOpen) {
    onOpen(() => refreshTaskDashboardRegions("mercure-open"));
    document.addEventListener("htmx:afterSettle", () => {
        if (appState._taskDashboardReadAfterLoad && document.getElementById("td-active-results")) {
            appState._taskDashboardReadAfterLoad = false;
            refreshTaskDashboardRegions("after-load");
        }
    });
}

/**
 * True while a styled confirm dialog is on screen, whether opening or open, and false for
 * one fading out.
 *
 * A confirm dialog is appended to `<body>`, outside the live-refreshed regions, so a refresh
 * swap does not close it. It detaches the button the dialog is about to act on.
 * @returns {boolean}
 */
function isConfirmDialogOpen() {
    return document.querySelector(".confirm-backdrop:not(.confirm-backdrop--leaving)") !== null;
}

/**
 * Reloads the two dashboard regions a bulk action invalidates.
 *
 * Both regions own an `hx-trigger="refresh"` and `#task-activity-content` does not. The shell
 * in task-dashboard-panel.php declares `hx-trigger="load, refresh"` with
 * `hx-swap="outerHTML"`, so on `load` it replaces itself with the response, whose root is a
 * bare `<div id="task-activity-content">`. Triggering the container fires an event that
 * bubbles up, away from the two children that listen, and swaps nothing.
 *
 * History is refreshed because the bulk-selected rows live there. Active Now is refreshed
 * because listJobs() pages over every job, so a running job appears in history too and can be
 * bulk-marked terminal, which retires its card.
 *
 * The acting tab calls it directly, so the list updates where Mercure is disabled or the hub
 * is unreachable, and every tab calls it on a task.jobs.mutated broadcast. The acting tab
 * therefore refreshes twice per bulk action, which costs two extra GETs on a manual click and
 * buys not throttling, which could drop a second tab's newer broadcast.
 *
 * @param {string} reason
 */
export function refreshTaskDashboardRegions(reason = "bulk-action") {
    if (!window.htmx || !document.getElementById("task-activity-content")) {
        return;
    }

    // This is the hazard triggerTaskActivityRefresh guards. A region swapped out from under
    // an open confirm dialog detaches the button its deferred issueRequest() fires, and the
    // action is lost without a word.
    if (isConfirmDialogOpen()) {
        if (appState._taskDashboardRegionRefreshTimer === null) {
            appState._taskDashboardRegionRefreshTimer = window.setTimeout(() => {
                appState._taskDashboardRegionRefreshTimer = null;
                refreshTaskDashboardRegions(`${reason}-deferred`);
            }, 300);
        }
        return;
    }

    const regions = ["td-history-results", "td-active-results"]
        .map((id) => document.getElementById(id))
        .filter((region) => region !== null);
    // The shell is #task-activity-content itself until its first answer replaces it, and that
    // answer may have been drawn before the change this read is for, so the read waits for the
    // regions, which installTaskDashboardResync() runs once they have settled.
    if (regions.length === 0) {
        appState._taskDashboardReadAfterLoad = true;
        return;
    }
    regions.forEach((region) => window.htmx.trigger(region, "refresh"));
}

/**
 * @param {boolean} force
 * @param {string} reason
 */
export function triggerTaskActivityRefresh(force = false, reason = "manual") {
    if (!window.htmx) {
        return;
    }

    const dashboard = document.getElementById("task-activity-content");
    if (!dashboard) {
        return;
    }

    // A result region is not swapped out from under an open confirm dialog. The cancel
    // dialog lives on `<body>` and the button it fires lives inside a refreshed region, so a
    // swap now detaches that button, the htmx-confirm bridge's deferred issueRequest()
    // targets a dead node, and the cancel is lost without a word. Under an active scan
    // Mercure streams updates at about 2 Hz, so without this guard canceling a running job
    // almost never works. The swap waits for the dialog to close, and it heals itself,
    // because it is checked again on every firing and a still-streaming scan, or the trailing
    // timer below, swaps once the dialog has gone.
    if (isConfirmDialogOpen()) {
        if (appState._taskActivityRefreshTrailingTimer === null) {
            appState._taskActivityRefreshTrailingTimer = window.setTimeout(() => {
                appState._taskActivityRefreshTrailingTimer = null;
                triggerTaskActivityRefresh(true, `${reason}-deferred`);
            }, 300);
        }
        return;
    }

    const now = Date.now();
    if (!force && (now - appState._lastTaskActivityRefreshAt) < 500) {
        // The refresh is throttled, and this may be a job's last event, such as its terminal
        // completed one, so one trailing refresh is scheduled rather than dropped without a
        // word. Without it a card freezes once no further Mercure event arrives to trigger
        // another.
        if (appState._taskActivityRefreshTrailingTimer === null) {
            const delay = 500 - (now - appState._lastTaskActivityRefreshAt);
            appState._taskActivityRefreshTrailingTimer = window.setTimeout(() => {
                appState._taskActivityRefreshTrailingTimer = null;
                triggerTaskActivityRefresh(true, `${reason}-trailing`);
            }, Math.max(delay, 0));
        }
        return;
    }

    appState._lastTaskActivityRefreshAt = now;
    const activeResults = document.getElementById("td-active-results");
    window.htmx.trigger(activeResults || dashboard, "refresh");
}

/**
 * @param {boolean} force
 * @param {string} reason
 */
/**
 * Opens one job's monitor into the shared modal anchor, for the deep link to a run, which is
 * `/tasks?job=N`. The page's own reading of it only keeps the remembered choices off the list.
 */
export function openDashboardJobFromQuery() {
    const params = new URLSearchParams(window.location.search);
    const job = Number.parseInt(params.get("job") || "", 10);
    if (!Number.isInteger(job) || job < 1 || !window.htmx) {
        return;
    }
    const anchor = document.getElementById("task-log-modal-anchor");
    if (!anchor) {
        return;
    }
    window.htmx.ajax("GET", "/partials/task-monitor/" + job, {
        target: "#task-log-modal-anchor",
        swap: "innerHTML",
    });
}

/*
 * The waits of the regions that leave out a run that waits for its start time.
 *
 * A place that shows what runs now, such as the top bar's task count or the sidebar's Task
 * Activity, leaves out a queued run that waits for a start time set on it, because that run is
 * not supposed to run yet. The run's start sends a live update when a worker takes it, but a run
 * that a concurrency limit or another run then holds sends none, so the region says in
 * `data-next-start-ms` how long until the first such run starts, and this fires the region's
 * `run-start-time-came` trigger then. Nothing polls: one wait is kept for each region, the one
 * the region drawn last asks for, and a region that names no start keeps none. Every swap on the
 * page sets the waits, so a wait the region still asks for with the same value is kept rather than
 * set again from the start, which would move it later with every swap of another region. They
 * live here, beside Active Now's own wait for its next change, because every page loads this module.
 */

/** The attribute a region carries with the milliseconds until the first waiting run starts. */
export const NEXT_START_ATTRIBUTE = "data-next-start-ms";

/** The event the region's `hx-trigger` names, which reads it again. */
export const START_TIME_CAME_EVENT = "run-start-time-came";

/** @type {Map<string, {asked: string, timer: number}>} The wait of each region, by its id, with the value it was set from. */
const waits = new Map();

/**
 * Sets the wait of every region that names a start, and clears the wait of a region that names
 * none now or has gone.
 */
export function scheduleStartTimeReads() {
    /** @type {Set<string>} */
    const named = new Set();
    document.querySelectorAll(`[${NEXT_START_ATTRIBUTE}]`).forEach((element) => {
        const id = element.id;
        const asked = String(element.getAttribute(NEXT_START_ATTRIBUTE) || "");
        const ms = Number.parseInt(asked, 10);
        if (id === "" || !Number.isFinite(ms) || ms <= 0) {
            return;
        }
        named.add(id);
        const previous = waits.get(id);
        if (previous !== undefined && previous.asked === asked) {
            return;
        }
        if (previous !== undefined) {
            window.clearTimeout(previous.timer);
        }
        waits.set(id, {asked, timer: window.setTimeout(() => {
            waits.delete(id);
            const region = document.getElementById(id);
            if (region && window.htmx) {
                window.htmx.trigger(region, START_TIME_CAME_EVENT);
            }
        }, ms)});
    });
    for (const [id, wait] of waits) {
        if (!named.has(id)) {
            window.clearTimeout(wait.timer);
            waits.delete(id);
        }
    }
}

let startTimeReadsInstalled = false;

/** Sets the waits now and again after every swap, which is when a region may name another start. */
export function installStartTimeReads() {
    if (startTimeReadsInstalled) {
        return;
    }
    startTimeReadsInstalled = true;
    document.addEventListener("htmx:afterSettle", scheduleStartTimeReads);
    scheduleStartTimeReads();
}
