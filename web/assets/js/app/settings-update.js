// The update card on the Status settings page. It exports the progress handler main.js wires
// and the page initializer.
//
// The card holds two buttons and two tasks. Check Now reads the release feed and renders
// again. Update downloads, verifies and launches the installer, which stops this service, so
// the last thing to arrive over Mercure is the run saying it launched and then the connection
// dies.
//
// It keeps the three rules the external-tools card keeps, for the same reasons. The buttons
// rearm on the completion event rather than on the POST returning, because the POST answers
// in milliseconds and a 45 MB download does not. The card refreshes only once the run has
// finished, because the state rows it reads are written at the end and an early refresh
// renders what is already on screen. A launch that failed outright, on CSRF or an engine
// refusal, answers an error banner and no job id, and nothing emits for it, so it ends on the
// response.
//
// A terminal event may never arrive. The publisher gates every task event on Mercure
// presence. A run whose only Status tab is not subscribed at that moment emits no
// `task.progress` at all, and there is nothing to replay once the tab is back. The card
// therefore asks the server what the job is doing after SILENCE_MS of quiet, and ends the
// run on the job's recorded status.
//
// The card does not nag, and nothing opens over a page. The dot in the sidebar, this card,
// and the dismissable reminder in the top bar's health badge are the whole of it.

import {parsePayload} from "app/json-payload";
import {requestJson} from "app/json-request";
import {setCallout} from "app/callout";
import {taskKey} from "app/dom";

const BUTTON_SELECTOR = "[data-update-action]";
const STATUS_ID = "update-status";
const CARD_ID = "update-card";
// Every status a job can end on. A missing one leaves the buttons disabled forever, because
// nothing finishes.
const TERMINAL_STATUSES = new Set(["completed", "completed_with_errors", "failed", "canceled"]);
// How long the card goes without a progress event before it asks the server. Long enough
// that a healthy run is driven by its events and never by this, short enough that a lost
// terminal event costs one wait rather than the rest of the page's life.
const SILENCE_MS = 20000;

/** @type {{jobId: string} | null} */
let activeRun = null;
let listenersInstalled = false;
/** Timer for the silence watchdog, 0 when none is armed. */
let watchdogId = 0;

/** @param {boolean} busy */
function setButtonsBusy(busy) {
    document.querySelectorAll(BUTTON_SELECTOR).forEach((element) => {
        const button = /** @type {HTMLButtonElement} */ (element);
        if (busy) {
            button.disabled = true;
            button.setAttribute("aria-busy", "true");
            button.dataset.updateBusy = "true";
            return;
        }
        if (button.dataset.updateBusy !== "true") {
            return;
        }
        button.disabled = false;
        button.setAttribute("aria-busy", "false");
        delete button.dataset.updateBusy;
    });
}

/**
 * @param {'queued'|'running'|'success'|'error'} state
 * @param {string} message
 */
function renderStatus(state, message) {
    const target = document.getElementById(STATUS_ID);
    if (!target) {
        return;
    }

    const active = state === "queued" || state === "running";
    target.setAttribute("role", "status");
    target.setAttribute("aria-live", "polite");
    target.setAttribute("aria-busy", active ? "true" : "false");
    setCallout(target, message, {
        tone: state === "error" ? "danger" : (state === "success" ? "success" : ""),
        icon: state === "error" ? "error-alert" : "status-success",
        busy: active,
    });
}

function stopWatchdog() {
    if (watchdogId === 0) {
        return;
    }
    clearTimeout(watchdogId);
    watchdogId = 0;
}

/** Restarts the silence window. Every event that belongs to the run is a sign of life. */
function armWatchdog() {
    stopWatchdog();
    watchdogId = setTimeout(reconcileWithServer, SILENCE_MS);
}

/**
 * Ends the run when the server says the job has finished.
 *
 * The job's recorded status is the authority. A download that narrates nothing for a minute
 * stays running, because only a finished job ends the card. A request that fails, or a run
 * whose job id never arrived, waits another window rather than guessing.
 *
 * A 404 ends the run. The job is gone, so no status will ever come back for it, and waiting
 * for one is the hang this watchdog exists to prevent.
 */
/**
 * Reads a running update's job again, because an update sent while live updates were down
 * reached nobody. main.js calls it each time they open.
 */
export function rereadUpdateRun() {
    if (activeRun && activeRun.jobId !== "") {
        stopWatchdog();
        void reconcileWithServer();
    }
}

async function reconcileWithServer() {
    watchdogId = 0;
    if (!activeRun || activeRun.jobId === "") {
        if (activeRun) {
            armWatchdog();
        }
        return;
    }

    let job = null;
    let missing = false;
    const response = await requestJson("/ui/tasks/" + encodeURIComponent(activeRun.jobId), {cache: "no-store"});
    if (response.ok) {
        const payload = response.data;
        job = payload?.data?.job ?? null;
    }
    missing = response.status === 404;

    // A progress event may have finished the run while the request was in flight.
    if (!activeRun) {
        return;
    }

    if (missing) {
        finishRun(false, "That did not finish.");
        return;
    }

    const status = String(job?.status || "").toLowerCase();
    if (!TERMINAL_STATUSES.has(status)) {
        armWatchdog();
        return;
    }

    const message = String(job.errorMessage || job.latestLogLine || "");
    finishRun(
        status === "completed",
        message || (status === "completed" ? "Done." : "That did not finish."),
    );
}

/** @param {boolean} success @param {string} message */
function finishRun(success, message) {
    endRun(success ? "success" : "error", message);
}

/** @param {"running" | "success" | "error"} state @param {string} message */
function endRun(state, message) {
    if (!activeRun) {
        return;
    }
    activeRun = null;
    stopWatchdog();
    setButtonsBusy(false);
    renderStatus(state, message);

    // Read what the check recorded again. It is scoped to the card, because the About section
    // around it carries the version and schema rows and swapping those changes nothing.
    document.getElementById(CARD_ID)?.dispatchEvent(new Event("refresh"));
}

/**
 * Whether this event belongs to the run being watched.
 *
 * The job id is unknown until the status banner is swapped in, so a task-key match is
 * accepted. Neither task allows a duplicate while running, so there is nothing else either of
 * them could be.
 *
 * @param {any} payload
 */
function matchesActiveRun(payload) {
    if (!activeRun || !payload || typeof payload !== "object") {
        return false;
    }
    if (![taskKey("updateCheck"), taskKey("installUpdate")].includes(String(payload.task_key || ""))) {
        return false;
    }
    const payloadJobId = String(payload.task_job_id || "");
    if (activeRun.jobId !== "" && payloadJobId !== "") {
        return payloadJobId === activeRun.jobId;
    }

    return true;
}

/**
 * Handles one task-progress event. main.js calls it, as the one owner of global window event
 * wiring.
 * @param {Event} event
 */
export function handleUpdateProgressEvent(event) {
    const payload = parsePayload(/** @type {CustomEvent} */ (event).detail);
    if (!matchesActiveRun(payload)) {
        return;
    }

    armWatchdog();

    const status = String(payload.status || "").toLowerCase();
    const message = String(payload.message || "");

    if (status === "queued") {
        return;
    }
    if (!TERMINAL_STATUSES.has(status)) {
        // The apply task narrates its download in bytes. Showing the task's own words is what
        // makes a 45 MB transfer read as progress rather than as a hang, which matters most
        // here, because the button that was pressed is the one that restarts the server.
        renderStatus("running", message || "Working…");
        return;
    }
    if (status === "completed" && String(payload.notice_title || "") !== "") {
        // The update installs now and is not in place yet, so nothing here says that it succeeded.
        endRun("running", message);
        return;
    }

    finishRun(
        status === "completed",
        message || (status === "completed" ? "Done." : "That did not finish."),
    );
}

/** Adopts the job id the server put on the status banner it swapped in. */
function adoptJobIdFromStatus() {
    if (!activeRun) {
        return;
    }
    const status = document.getElementById(STATUS_ID);
    const jobId = status ? String(status.dataset.taskJobId || "") : "";
    if (jobId !== "") {
        activeRun.jobId = jobId;
    }

    if (status && status.dataset.databaseActionState === "error") {
        activeRun = null;
        stopWatchdog();
        setButtonsBusy(false);
    }
}

function installListeners() {
    if (listenersInstalled) {
        return;
    }
    listenersInstalled = true;

    document.body.addEventListener("htmx:beforeRequest", (event) => {
        const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
        const element = detail?.elt;
        if (!(element instanceof Element) || !element.matches(BUTTON_SELECTOR)) {
            return;
        }
        activeRun = {jobId: ""};
        armWatchdog();
        setButtonsBusy(true);
        renderStatus(
            "queued",
            element.getAttribute("data-update-action") === "apply"
                ? "Starting the update…"
                : "Checking for updates…",
        );
    });

    document.body.addEventListener("htmx:afterSwap", adoptJobIdFromStatus);

    // A swap that rendered the card again brings fresh buttons with it, enabled, because the
    // server does not know one is running.
    document.body.addEventListener("htmx:afterSettle", () => {
        if (activeRun) {
            setButtonsBusy(true);
        }
    });

    const failRequest = (event) => {
        const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
        const element = detail?.elt;
        if (element instanceof Element && element.matches(BUTTON_SELECTOR)) {
            finishRun(false, "That could not be started.");
        }
    };
    document.body.addEventListener("htmx:responseError", failRequest);
    document.body.addEventListener("htmx:sendError", failRequest);
    document.body.addEventListener("htmx:timeout", failRequest);
}

export function initUpdateCard() {
    installListeners();
}
