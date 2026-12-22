import {parsePayload} from "app/json-payload";
import {elapsedMs, formatCount} from "app/count-formatter";
import {iconClasses} from "app/icons";
import {addMercureTopicsFromUrl, isMercureLive, onMercureEvent, onMercureOpen, removeMercureTopics} from "app/mercure-stream";
import {setValueTitle} from "app/value-title";

/**
 * The task monitor's stage body. It exports `initTaskStageMonitor`, `applyStageSnapshot` and
 * `elapsedLabel`.
 *
 * It is a module of its own rather than a branch inside task-monitor.js. That module is
 * per-file table machinery, holding HTMX inner refreshes, paging, filters, an
 * authoritative-pull fallback and abort and reswap hooks, and none of it applies to a fixed
 * list of a few rows patched in place. Threading a mode flag through all of it makes both
 * behaviors harder to read than either is alone.
 *
 * This module keeps a set of pre-rendered rows in step with `extra.stages` on the task's
 * progress events, and does nothing else.
 */

/** Names this panel's topics on the shared stream, so they can be withdrawn on close. */
const STREAM_TOPIC_KEY = "task-stage-monitor";

/** Removes the listener this panel registered on the shared stream. */
/** @type {(() => void) | null} */
let streamOff = null;
/** @type {((e: Event) => void) | null} */
let progressHandler = null;
let currentJobId = 0;
/** @type {number | null} */
let fallbackTimer = null;
/** @type {(() => void) | null} */
let streamOpenOff = null;

/**
 * A run with one of these shows its own line where it has no checklist, and a canceled one how far
 * it got, which its cancel's event carries. The others say it above.
 */
const LINE_STATUSES = new Set(["running", "completed", "completed_with_errors", "canceled"]);

const ACTIVE_STATUSES = new Set(["queued", "starting", "running", "cancel_requested"]);

/**
 * Whether the run this panel describes has ended.
 *
 * It is read from the shell's `data-run-over` rather than held in a module variable. The
 * server stamps that attribute on the first paint, because a historical job opens from the
 * dashboard already finished, and {@link applyOverall} updates it when a run ends with the
 * panel open. One attribute has both writers, where a module-local copy starts life wrong on
 * every panel opened for a job that was already over.
 *
 * @returns {boolean}
 */
function runIsOver() {
    const modal = document.getElementById("task-monitor-modal");
    return modal !== null && modal.dataset.runOver === "1";
}

/**
 * Whether the run this panel describes failed, which the shell's `data-run-failed` says. The
 * server stamps it on the first paint and {@link applyOverall} keeps it, as with `data-run-over`.
 *
 * @returns {boolean}
 */
function runFailed() {
    const modal = document.getElementById("task-monitor-modal");
    return modal !== null && modal.dataset.runFailed === "1";
}

/**
 * The icon for one state. The shapes differ rather than the colors alone, so the difference
 * survives a monochrome glance and a color-blind reader. It mirrors the server-rendered first
 * paint in task-monitor-stages.php, and the two agree, or a row changes appearance the
 * instant the first live event arrives and implies a state change that never happened.
 *
 * The spinner is the one state that also depends on the run. A stored checklist can name a
 * stage active on a job that failed or was canceled, because that is where it stopped, and
 * drawing that literally leaves a finished job spinning. The view carries the same guard.
 *
 * @param {string} state
 * @returns {string}
 */
function iconFor(state) {
    switch (state) {
        case "active":
    return runIsOver() ? "fa-solid fa-circle-stop" : `${iconClasses("busy-spinner")} fa-spin`;
        case "done":
            return iconClasses("status-success");
        case "skipped":
            return "fa-solid fa-circle-minus";
        case "failed":
            return iconClasses("status-failed");
        case "partial":
            return iconClasses("status-warning");
        default:
            return "fa-regular fa-circle";
    }
}

/**
 * The row's state in a word or two, which its own column holds on one line. It mirrors
 * task-monitor-stages.php.
 *
 * @param {string} state
 * @returns {string}
 */
function wordFor(state) {
    const over = runIsOver();
    switch (state) {
        case "active":
            // The present tense promises something the run no longer has, and a row still
            // active on a run that failed is where it failed.
            if (over) {
                return runFailed() ? "failed" : "stopped";
            }
            return "running";
        case "done":
            return "done";
        case "skipped":
            return "nothing to do";
        case "failed":
            return "failed";
        case "partial":
            return "done with errors";
        default:
            return over ? "not reached" : "waiting";
    }
}

/**
 * @param {number} value
 * @returns {string}
 */
function group(value) {
    return formatCount(value);
}

/**
 * How long a step has been running, or ran for, written as `<1s`, `42s`, `3m 12s` or
 * `1h 04m`.
 *
 * It writes through app/count-formatter, as App\Core\Progress\Stage::elapsedLabel(), which
 * paints the first version of the same list on the server, writes through DurationFormatter. The
 * two agree, or a duration reformats itself the instant the first live event arrives and implies
 * the number changed where only the code that printed it did.
 *
 * @param {unknown} value the milliseconds the step took
 * @returns {string} "" where the step was never timed
 */
export function elapsedLabel(value) {
    if (value === null || value === undefined || value === "") {
        return "";
    }
    const ms = Number(value);
    if (!Number.isFinite(ms)) {
        return "";
    }

    return elapsedMs(Math.max(0, ms));
}

/**
 * One row's counter: `done / total`, or the figure of a stage with no total, as in `71 titles,
 * 3,707 files` that a finished media server read or `149,000 of 296,000 tracks` that one walks
 * now, or "".
 *
 * A stage with no counter is not a failure to report: a keyset sweep and a directory walk
 * cannot know a total without doing the work twice, so the note carries a rising figure.
 * It mirrors App\Core\Progress\Stage::countLabel().
 *
 * @param {{done: ?number, total: ?number, figure?: string}} stage
 * @returns {string}
 */
function countFor(stage) {
    const total = Number(stage.total);
    const done = Number(stage.done);
    if (!Number.isFinite(total) || total <= 0) {
        return typeof stage.figure === "string" ? stage.figure : "";
    }
    return `${group(Number.isFinite(done) ? done : 0)} / ${group(total)}`;
}

/**
 * One row's counter cell: what {@link countFor} says, or nothing for a step that has not
 * started, because a step counts nothing before it starts. It mirrors task-monitor-stages.php.
 *
 * @param {{done: ?number, total: ?number, state: string, figure?: string}} stage
 * @returns {string}
 */
function countCellFor(stage) {
    return stage.state === "pending" ? "" : countFor(stage);
}

/**
 * Builds the rows for a panel that opened before its run had published a checklist.
 *
 * The monitor is offered for every job, so the panel opens in the window between a job
 * starting and its first checklist reaching the row. The server has nothing to render there,
 * and the first paint is the line saying it is waiting for the task to report its stages,
 * with no rows. Patching alone leaves the panel empty for good, and the arriving payload
 * removes the waiting line on its way to updating nothing, so a checklist appears and then
 * vanishes, which is the most alarming thing this panel could do.
 *
 * It is called for an empty list alone. Once rows exist they are patched in place and never
 * rebuilt, because the list is declared before the run and does not change during it, so
 * rebuilding reflows the panel under a reader mid-scan for nothing.
 *
 * It builds with createElement rather than innerHTML, because a stage label is server data
 * and this is the one path that would otherwise interpolate it into markup.
 *
 * @param {Element} list
 * @param {Array<*>} stages
 */
function buildRows(list, stages) {
    stages.forEach((raw) => {
        const item = buildRow(raw);
        if (item) {
            list.appendChild(item);
        }
    });
}

/**
 * One row for a stage, or null for a stage with no key.
 *
 * @param {*} raw
 * @returns {HTMLLIElement|null}
 */
function buildRow(raw) {
    const key = String(raw?.key || "");
    if (key === "") {
        return null;
    }
    const state = String(raw.state || "pending");

    const item = document.createElement("li");
    item.className = `tms-stage is-${state}`;
    item.dataset.stageKey = key;

    const icon = document.createElement("i");
    icon.className = `tms-stage-icon ${iconFor(state)}`;
    icon.setAttribute("data-stage-icon", "");

    // The name holds the step's label and, on a muted line under it, the note that says in
    // whole sentences what the counter cannot.
    const name = document.createElement("span");
    name.className = "tms-stage-name";
    const label = document.createElement("span");
    label.className = "tms-stage-label";
    label.textContent = String(raw.label || key);
    setValueTitle(label, label.textContent);
    const note = document.createElement("span");
    note.className = "tms-stage-note";
    note.setAttribute("data-stage-note", "");
    note.hidden = true;
    name.append(label, note);

    const stateCell = document.createElement("span");
    stateCell.className = "tms-stage-state";
    stateCell.setAttribute("data-stage-state", "");

    const count = document.createElement("span");
    count.className = "tms-stage-count";
    count.setAttribute("data-stage-count", "");

    // It is built empty and always built, because the duration column is a grid track and
    // a cell that appears only once a step has been timed shifts the two columns beside it
    // under a reader mid-scan.
    const elapsed = document.createElement("span");
    elapsed.className = "tms-stage-elapsed";
    elapsed.setAttribute("data-stage-elapsed", "");

    item.append(icon, name, stateCell, count, elapsed);

    return item;
}

/**
 * Adds the rows a payload names that the list does not have, each after the row the payload
 * puts before it, or first when it puts none before it.
 *
 * A scan's Changed Folders row is the one such row. It is no step of the plan, because only the
 * end of media info tells whether any folder changed during the scan, so the scan names it once
 * it starts the walk. This adds rows and moves none, so the steps of the plan keep their order,
 * and a row the payload no longer names is removed by {@link removeDroppedRows}, which runs first.
 *
 * @param {Element} list
 * @param {Array<*>} stages
 */
function addNewRows(list, stages) {
    let before = null;
    stages.forEach((raw) => {
        const key = String(raw?.key || "");
        if (key === "") {
            return;
        }
        const existing = list.querySelector(`[data-stage-key="${CSS.escape(key)}"]`);
        if (existing) {
            before = existing;
            return;
        }
        const item = buildRow(raw);
        if (!item) {
            return;
        }
        if (before) {
            before.after(item);
        } else {
            list.prepend(item);
        }
        before = item;
    });
}

/**
 * Removes the rows a checklist no longer names, such as the Radarr step of a scan that found
 * no movie folder in its scope once it had walked the files and dropped that step from its
 * plan. A payload with no stages names nothing about the list, so it removes nothing.
 *
 * @param {Element} list
 * @param {Array<*>} stages
 */
function removeDroppedRows(list, stages) {
    if (stages.length === 0) {
        return;
    }
    const named = new Set(stages.map((raw) => String(raw?.key || "")));
    list.querySelectorAll("[data-stage-key]").forEach((item) => {
        if (!named.has(/** @type {HTMLElement} */ (item).dataset.stageKey || "")) {
            item.remove();
        }
    });
}

/**
 * Draws what the run could not do, a row each, as task-monitor-stages.php draws it on the first
 * paint, and hides it while the payload holds none.
 *
 * @param {unknown} failed The payload's list: its title, columns, rows, and how many more there were.
 */
function renderFailed(failed) {
    const section = /** @type {HTMLElement | null} */ (document.querySelector("[data-stage-failed]"));
    if (!section) {
        return;
    }
    const list = failed && typeof failed === "object" ? /** @type {{title?: unknown, columns?: unknown, rows?: unknown, more?: unknown}} */ (failed) : {};
    const columns = Array.isArray(list.columns) ? list.columns.map(String) : [];
    const rows = Array.isArray(list.rows) ? list.rows.filter(Array.isArray) : [];
    const more = Number.isFinite(list.more) ? Number(list.more) : 0;
    section.hidden = rows.length === 0;
    const title = section.querySelector("[data-stage-failed-title]");
    if (title) {
        title.textContent = typeof list.title === "string" ? list.title : "";
    }
    const head = section.querySelector("[data-stage-failed-head]");
    if (head) {
        head.replaceChildren(...columns.map((column) => {
            const cell = document.createElement("th");
            cell.textContent = column;
            return cell;
        }));
    }
    const body = section.querySelector("[data-stage-failed-rows]");
    if (body) {
        body.replaceChildren(...rows.map((row) => {
            const line = document.createElement("tr");
            line.append(...row.map((value, index) => {
                const cell = document.createElement("td");
                cell.dataset.label = columns[index] ?? "";
                cell.textContent = String(value);
                return cell;
            }));
            return line;
        }));
    }
    const moreLine = /** @type {HTMLElement | null} */ (section.querySelector("[data-stage-failed-more]"));
    if (moreLine) {
        moreLine.hidden = more <= 0;
        moreLine.textContent = more > 0 ? `${formatCount(more)} ${more === 1 ? "more is" : "more are"} not listed.` : "";
    }
}

/**
 * Applies a checklist to the rendered rows.
 *
 * It patches by key. It builds every row where the list is empty, which {@link buildRows}
 * does, and after that adds a row the payload names and the list does not have, in the place
 * the payload gives it, which {@link addNewRows} does, and removes a row the payload no longer
 * names, which {@link removeDroppedRows} does. It reorders none, because the steps of the plan
 * are declared before the run starts and keep their order.
 *
 * @param {{stages?: Array<*>, tail?: string}} payload
 */
export function applyStageSnapshot(payload) {
    const list = document.querySelector("[data-stage-list]");
    if (!list || !payload || typeof payload !== "object") {
        return;
    }

    const stages = Array.isArray(payload.stages) ? payload.stages : [];
    if (stages.length > 0 && list.querySelector("[data-stage-key]") === null) {
        buildRows(list, stages);
    } else {
        removeDroppedRows(list, stages);
        addNewRows(list, stages);
    }

    stages.forEach((raw) => {
        if (!raw || typeof raw !== "object") {
            return;
        }
        const key = String(raw.key || "");
        if (key === "") {
            return;
        }
        const row = list.querySelector(`[data-stage-key="${CSS.escape(key)}"]`);
        if (!row) {
            return;
        }

        const state = String(raw.state || "pending");
        ["pending", "active", "done", "skipped", "failed", "partial"].forEach((known) => row.classList.remove(`is-${known}`));
        row.classList.add(`is-${state}`);

        const icon = row.querySelector("[data-stage-icon]");
        if (icon) {
            icon.className = `tms-stage-icon ${iconFor(state)}`;
        }

        const stage = {
            done: raw.done === null || raw.done === undefined ? null : Number(raw.done),
            total: raw.total === null || raw.total === undefined ? null : Number(raw.total),
            note: typeof raw.note === "string" ? raw.note : "",
            figure: typeof raw.figure === "string" ? raw.figure : "",
            state,
        };
        const count = row.querySelector("[data-stage-count]");
        if (count) {
            count.textContent = countCellFor(stage);
        }
        const stateCell = row.querySelector("[data-stage-state]");
        if (stateCell) {
            stateCell.textContent = wordFor(state);
        }
        const note = /** @type {HTMLElement | null} */ (row.querySelector("[data-stage-note]"));
        if (note) {
            note.textContent = stage.note;
            note.hidden = stage.note === "";
        }

        const elapsed = row.querySelector("[data-stage-elapsed]");
        if (elapsed) {
            // It is written every time, including back to "". A producer that stops reporting
            // a duration for a row says it no longer has one, and a stale figure left in
            // place is read as belonging to whatever the row says now.
            elapsed.textContent = elapsedLabel(raw.elapsed_ms);
        }
    });

    const metrics = document.querySelector("[data-stage-metrics]");
    if (metrics) {
        metrics.replaceChildren();
        const reported = Array.isArray(payload.metrics) ? payload.metrics : [];
        reported.forEach((metric) => {
            if (typeof metric?.label !== "string" || !Number.isFinite(metric?.value)) {
                return;
            }
            const item = document.createElement("div");
            item.className = "stat-tile";
            const label = document.createElement("dt");
            label.className = "stat-tile__label";
            label.textContent = metric.label;
            const value = document.createElement("dd");
            value.className = "stat-tile__value";
            value.textContent = formatCount(Number(metric.value));
            item.append(label, value);
            metrics.appendChild(item);
        });
        metrics.hidden = metrics.childElementCount === 0;
    }

    renderFailed(payload.failed);

    // The tail is work belonging to no stage, such as the scan's convergence merge, which
    // runs after every phase has closed. It is hidden while empty, so the row appears only
    // when it has something to say.
    const tail = document.querySelector("[data-stage-tail]");
    const tailText = document.querySelector("[data-stage-tail-text]");
    const tailValue = typeof payload.tail === "string" ? payload.tail : "";
    if (tail && tailText) {
        tailText.textContent = tailValue;
        if (tailValue === "" || runIsOver()) {
            tail.setAttribute("hidden", "");
        } else {
            tail.removeAttribute("hidden");
        }
    }

    const loading = document.getElementById("tms-loading");
    if (loading && stages.length > 0) {
        loading.remove();
    }
}

/**
 * Redraws the rows a run left behind when it ended.
 *
 * It runs on every terminal event and is idempotent. The event that ends a run does not have
 * to carry a checklist: a task whose producer has torn its live state down reports no news on
 * its terminal emit, so a finished checklist is not overwritten by an empty one. Without
 * this the panel keeps the rows it had, spinner and all, for as long as it is left open.
 *
 * It touches the icon and the state word of the rows still active or waiting, because a
 * spinner and the words running and waiting are claims that are no longer true. Their notes
 * and counters stay, because they say where the run stopped.
 */
function freezeStoppedRows() {
    document.querySelectorAll("[data-stage-key].is-active").forEach((row) => {
        const icon = row.querySelector("[data-stage-icon]");
        if (icon) {
            icon.className = `tms-stage-icon ${iconFor("active")}`;
        }
        const stateCell = row.querySelector("[data-stage-state]");
        if (stateCell) {
            stateCell.textContent = wordFor("active");
        }
    });
    document.querySelectorAll("[data-stage-key].is-pending [data-stage-state]").forEach((stateCell) => {
        stateCell.textContent = wordFor("pending");
    });
}

/**
 * Applies the overall status and percent, which live outside the checklist.
 *
 * @param {{status?: string, percent?: number, message?: string}} payload
 */
function applyOverall(payload) {
    const percent = Math.max(0, Math.min(100, Math.round(Number(payload.percent))));
    if (Number.isFinite(percent)) {
        const label = document.querySelector("[data-stage-percent]");
        const fill = /** @type {HTMLElement | null} */ (document.querySelector("[data-stage-progress-fill]"));
        if (label) {
            label.textContent = `${percent}%`;
        }
        if (fill) {
            fill.style.width = `${percent}%`;
        }
    }

    const status = String(payload.status || "").toLowerCase();
    const statusLabel = document.querySelector("[data-stage-status-label]");
    if (statusLabel && status !== "") {
        statusLabel.textContent = status.charAt(0).toUpperCase() + status.slice(1).replace(/_/g, " ");
    }

    // The flag every row is drawn through, which runIsOver() reads. It is written from the
    // status on every event rather than latched on the first terminal one, so it describes the
    // last thing the job said, and it is set before the rows below are touched, because
    // iconFor() and wordFor() read it.
    const modal = document.getElementById("task-monitor-modal");
    if (modal && status !== "") {
        modal.dataset.runOver = ACTIVE_STATUSES.has(status) ? "0" : "1";
        modal.dataset.runFailed = status === "failed" ? "1" : "0";
        modal.dataset.runErrors = status === "completed_with_errors" ? "1" : "0";
    }
    const loading = document.getElementById("tms-loading");
    if (loading && status !== "") {
        // A run with no checklist shows what it said last. It mirrors task-monitor-stages.php.
        const line = LINE_STATUSES.has(status) && typeof payload.message === "string" ? payload.message.trim() : "";
        const message = line !== "" ? line : loading.getAttribute("data-empty-" + status);
        const text = loading.querySelector("span:last-child");
        if (message && text) {
            text.textContent = message;
        }
        if (!ACTIVE_STATUSES.has(status)) {
            loading.querySelector(".spinner")?.remove();
        }
    }

    // A finished run has no spinning stage left to show. The rows keep their final states,
    // saying which of them ran and which had nothing to do, because that record is the other
    // half of what this panel is for.
    if (!ACTIVE_STATUSES.has(status) && status !== "") {
        freezeStoppedRows();
        const cancel = document.getElementById("task-monitor-cancel-btn");
        if (cancel) {
            cancel.remove();
        }
        const tail = document.querySelector("[data-stage-tail]");
        if (tail) {
            tail.setAttribute("hidden", "");
        }
    }
}

/**
 * @param {*} payload
 */
function handlePayload(payload) {
    if (!payload || typeof payload !== "object") {
        return;
    }
    if (Number.parseInt(String(payload.task_job_id || ""), 10) !== currentJobId) {
        return;
    }

    applyOverall(payload);
    // It reads the top level rather than `extra`, because TaskProgressEvent::toArray() merges
    // the extra bag into the payload rather than nesting it, so what the emit calls
    // `extra['stages']` arrives here as `payload.stages`.
    if (payload.stages) {
        applyStageSnapshot(payload.stages);
    }
}

/**
 * True while a monitor with a stage checklist is on screen: a stage-mode run's main column,
 * or a file-mode run's side panel.
 */
function modalIsOpen() {
    const modal = document.getElementById("task-monitor-modal");
    return modal !== null && modal.querySelector("[data-stage-list]") !== null;
}

/**
 * Opens the stage monitor for one job.
 *
 * @param {number} jobId
 * @param {string} mercureUrl
 */
export function initTaskStageMonitor(jobId, mercureUrl) {
    stopTaskStageMonitor();
    currentJobId = Number.parseInt(String(jobId), 10) || 0;
    if (currentJobId < 1) {
        return;
    }

    // There are two sources. The per-job topic carries the full progress stream, which is
    // what works in production: the publisher sends intermediate progress to /tasks/{jobId}
    // alone and only milestones to the global /tasks. The window event is redispatched by
    // mercure.js from the page's own global subscription and is the only one alive in
    // development, where the router short-circuits the hub and mercureUrl arrives empty.
    // Patching is idempotent, so a payload arriving on both costs one redundant DOM write.
    progressHandler = /** @type {(e: Event) => void} */ ((event) => {
        if (!modalIsOpen()) {
            stopTaskStageMonitor();
            return;
        }
        const detail = /** @type {CustomEvent} */ (event).detail;
        try {
            handlePayload(typeof detail === "string" ? parsePayload(detail) : detail);
        } catch {
            // A malformed frame does not take the panel down.
        }
    });
    window.addEventListener("task-progress-event", progressHandler);
    const modal = document.getElementById("task-monitor-modal");
    if (modal?.dataset.monitorMode === "stages") {
        const refresh = () => {
            if (!modalIsOpen()) {
                stopTaskStageMonitor();
                return;
            }
            if (runIsOver()) {
                if (fallbackTimer !== null) {
                    window.clearInterval(fallbackTimer);
                    fallbackTimer = null;
                }
                return;
            }
            document.getElementById("task-monitor-footer")?.dispatchEvent(new CustomEvent("task-monitor-footer-refresh", {bubbles: true}));
        };
        streamOpenOff = onMercureOpen(refresh);
        fallbackTimer = window.setInterval(() => {
            if (!isMercureLive()) {
                refresh();
            }
        }, 5000);
    }

    if (typeof mercureUrl === "string" && mercureUrl !== "") {
        // The topics come from the subscribe URL the partial rendered, so MercureTopics on
        // the server stays the only place a topic string is spelled. They are withdrawn on
        // close, because the server suppresses a publish to a topic nobody subscribes to.
        addMercureTopicsFromUrl(STREAM_TOPIC_KEY, mercureUrl);
        const taskProgress = window.mediaUiBootstrap?.mercure?.events?.TASK_PROGRESS || "task.progress";
        streamOff = onMercureEvent(taskProgress, (frame) => {
            if (!modalIsOpen()) {
                stopTaskStageMonitor();
                return;
            }
            try {
                handlePayload(JSON.parse(String(frame.data)));
            } catch {
                // Ignored, for the reason above.
            }
        });
    }
}

export function stopTaskStageMonitor() {
    if (fallbackTimer !== null) {
        window.clearInterval(fallbackTimer);
        fallbackTimer = null;
    }
    streamOpenOff?.();
    streamOpenOff = null;
    if (progressHandler) {
        window.removeEventListener("task-progress-event", progressHandler);
        progressHandler = null;
    }
    if (streamOff) {
        streamOff();
        streamOff = null;
    }
    removeMercureTopics(STREAM_TOPIC_KEY);
    currentJobId = 0;
}
