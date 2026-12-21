// The external-tool install card on the Media Tools settings page, and the Working Directory
// section of the Tasks page. It exports the progress handler main.js wires and the page
// initializers.
//
// The button posts, the server queues a task, and everything after that arrives as Mercure
// task-progress events. This module is the state that connects the three: which install is in
// flight, what its job id turned out to be, and what to render again when it ends.
//
// It exists to keep two rules. The buttons rearm on the completion event rather than on a
// timer or on the POST returning, because the POST returns in milliseconds and the download
// takes a minute, so rearming there offers a second Install over a running one. The rows
// refresh only once the run has finished, because the installed version is read off a marker
// file that does not exist until the last step, so an early refresh renders the card in the
// state it was already in.
//
// A terminal event may never arrive. The publisher gates every task event on Mercure
// presence, so an install that runs while no tab is subscribed to `/tasks` emits no
// `task.progress` at all, and nothing is buffered to replay once one subscribes again. The
// card therefore asks the server what the job is doing after SILENCE_MS of quiet, and ends
// the install on the job's recorded status.

import {parsePayload} from "app/json-payload";
import {requestJson} from "app/json-request";
import {setCallout} from "app/callout";
import {taskKey} from "app/dom";

const BUTTON_SELECTOR = "[data-tool-install]";
const STATUS_ID = "managed-tools-status";
const CARD_ID = "managed-tools-list";
// Every status a job can end on. A missing one leaves the buttons disabled forever, because
// nothing finishes.
const TERMINAL_STATUSES = new Set(["completed", "completed_with_errors", "failed", "canceled"]);
// How long the card goes without a progress event before it asks the server. Long enough
// that a healthy install is driven by its events and never by this, short enough that a lost
// terminal event costs one wait rather than the rest of the page's life.
const SILENCE_MS = 20000;

/** @type {{jobId: string} | null} */
let activeInstall = null;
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
            button.dataset.toolInstallBusy = "true";
            return;
        }
        if (button.dataset.toolInstallBusy !== "true") {
            return;
        }
        button.disabled = false;
        button.setAttribute("aria-busy", "false");
        delete button.dataset.toolInstallBusy;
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

/** Restarts the silence window. Every event that belongs to the install is a sign of life. */
function armWatchdog() {
    stopWatchdog();
    watchdogId = setTimeout(reconcileWithServer, SILENCE_MS);
}

/**
 * Ends the install when the server says the job has finished.
 *
 * The job's recorded status is the authority. A download that narrates nothing for a minute
 * stays running, because only a finished job ends the card. A request that fails, or an
 * install whose job id never arrived, waits another window rather than guessing.
 *
 * A 404 ends the install. The job is gone, so no status will ever come back for it, and
 * waiting for one is the hang this watchdog exists to prevent.
 */
/**
 * Reads a running install's job again, because an update sent while live updates were down
 * reached nobody. main.js calls it each time they open.
 */
export function rereadToolInstall() {
    if (activeInstall && activeInstall.jobId !== "") {
        stopWatchdog();
        void reconcileWithServer();
    }
}

async function reconcileWithServer() {
    watchdogId = 0;
    if (!activeInstall || activeInstall.jobId === "") {
        if (activeInstall) {
            armWatchdog();
        }
        return;
    }

    let job = null;
    let missing = false;
    const response = await requestJson("/ui/tasks/" + encodeURIComponent(activeInstall.jobId), {cache: "no-store"});
    if (response.ok) {
        const payload = response.data;
        job = payload?.data?.job ?? null;
    }
    missing = response.status === 404;

    // A progress event may have finished the install while the request was in flight.
    if (!activeInstall) {
        return;
    }

    if (missing) {
        finishInstall(false, "The install did not finish.");
        return;
    }

    const status = String(job?.status || "").toLowerCase();
    if (!TERMINAL_STATUSES.has(status)) {
        armWatchdog();
        return;
    }

    const message = String(job.errorMessage || job.latestLogLine || "");
    finishInstall(status === "completed", closingMessage(status, message));
}

/**
 * What the banner says at the end. The last line of a canceled run is the download it was in the
 * middle of, which would read as one that still runs.
 *
 * @param {string} status
 * @param {string} message
 */
function closingMessage(status, message) {
    if (status === "canceled") {
        return "The install was stopped.";
    }
    return message || (status === "completed" ? "Install complete." : "The install did not finish.");
}

/** @param {boolean} success @param {string} message */
function finishInstall(success, message) {
    if (!activeInstall) {
        return;
    }
    activeInstall = null;
    stopWatchdog();
    setButtonsBusy(false);
    renderStatus(success ? "success" : "error", message);

    // Read what is installed and what runs again. It is scoped to the card, because the six
    // tool-path inputs live in the same section and swapping those throws away whatever was
    // typed into one.
    document.getElementById(CARD_ID)?.dispatchEvent(new Event("refresh"));
}

/**
 * Whether this event belongs to the install being watched.
 *
 * The job id is unknown until the status banner is swapped in, so a task-key match is
 * accepted. This task runs one job at a time, because `allowDuplicateWhileRunning` is false,
 * so there is nothing else it could be.
 *
 * @param {any} payload
 */
function matchesActiveInstall(payload) {
    if (!activeInstall || !payload || typeof payload !== "object") {
        return false;
    }
    if (String(payload.task_key || "") !== taskKey("installExternalTools")) {
        return false;
    }
    const payloadJobId = String(payload.task_job_id || "");
    if (activeInstall.jobId !== "" && payloadJobId !== "") {
        return payloadJobId === activeInstall.jobId;
    }

    return true;
}

/**
 * Handles one task-progress event. main.js calls it, as the one owner of global window event
 * wiring.
 * @param {Event} event
 */
export function handleToolInstallProgressEvent(event) {
    const payload = parsePayload(/** @type {CustomEvent} */ (event).detail);
    if (!matchesActiveInstall(payload)) {
        return;
    }

    armWatchdog();

    const status = String(payload.status || "").toLowerCase();
    const message = String(payload.message || "");

    if (status === "queued") {
        return;
    }
    if (!TERMINAL_STATUSES.has(status)) {
        // The task narrates each package, naming it and counting its bytes. Showing the
        // task's own words rather than a fixed label is what makes a 34 MB download read as
        // progress rather than as a hang.
        renderStatus("running", message || "Installing external tools…");
        return;
    }

    finishInstall(status === "completed", closingMessage(status, message));
}

/** Adopts the job id the server put on the status banner it swapped in. */
function adoptJobIdFromStatus() {
    if (!activeInstall) {
        return;
    }
    const status = document.getElementById(STATUS_ID);
    const jobId = status ? String(status.dataset.taskJobId || "") : "";
    if (jobId !== "") {
        activeInstall.jobId = jobId;
    }

    // A launch that failed outright, on CSRF, an unknown package or an engine refusal,
    // answers an error banner and no job id. Nothing emits for it, so it ends here or the
    // buttons stay disabled until the page is reloaded.
    if (status && status.dataset.databaseActionState === "error") {
        activeInstall = null;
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
        activeInstall = {jobId: ""};
        armWatchdog();
        setButtonsBusy(true);
        renderStatus("queued", "Starting the download…");
    });

    document.body.addEventListener("htmx:afterSwap", adoptJobIdFromStatus);

    // A swap that rendered the card again, after an install finished or a refresh was asked
    // for, brings fresh buttons with it, enabled, because the server does not know one is
    // running.
    document.body.addEventListener("htmx:afterSettle", () => {
        if (activeInstall) {
            setButtonsBusy(true);
        }
    });

    const failRequest = (event) => {
        const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
        const element = detail?.elt;
        if (element instanceof Element && element.matches(BUTTON_SELECTOR)) {
            finishInstall(false, "The install could not be started.");
        }
    };
    document.body.addEventListener("htmx:responseError", failRequest);
    document.body.addEventListener("htmx:sendError", failRequest);
    document.body.addEventListener("htmx:timeout", failRequest);
}

/**
 * Keeps the Custom Directory warning and the temp-directory field in step with the
 * placement choice.
 *
 * Both are presentation. The server decides what the setting means, refuses a blank custom
 * directory on save, and renders the correct state on load. This spares the reader a round
 * trip to find out that the field in front of them does nothing.
 *
 * The control is a combobox rather than a `<select>`. `#temp-placement` is the element the
 * widget builds into, the value lives in a hidden `<input name="temp_placement">` the widget
 * appends, and that input is what dispatches the bubbling `change`. So this listens on the
 * document and reads that input. Delegating also makes the widget's init order irrelevant,
 * which matters because the combobox builds itself from `data-combo` after page init runs.
 */
function installPlacementListener() {
    const warning = document.getElementById("temp-placement-warning");
    const tempDir = document.getElementById("temp-dir");

    const apply = () => {
        const hidden = document.querySelector("input[name=\"temp_placement\"]");
        if (!hidden) {
            return;
        }
        const custom = hidden.value === "custom";
        if (warning) {
            warning.hidden = !custom;
        }
        if (tempDir) {
            tempDir.disabled = !custom;
        }
    };

    document.addEventListener("change", (event) => {
        const target = /** @type {HTMLElement | null} */ (event.target);
        if (target && target.getAttribute && target.getAttribute("name") === "temp_placement") {
            apply();
        }
    });
    apply();
}

export function initToolsCard() {
    installListeners();
}

/** Initializes the Tasks page's Working Directory section. */
export function initWorkingDirectory() {
    installPlacementListener();
}
